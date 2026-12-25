#!/usr/bin/env bash
# Installs Keep in a new Laravel app and deploys it the way the quick start says.
#
# Usage: KEEP_AWS_ENDPOINT=http://127.0.0.1:5055 tests/install.sh <laravel version> [store]
# The stores are aws-ssm, aws-secrets-manager and sops. SOPS needs age-keygen instead of an endpoint.
# The endpoint must be a local stand-in for AWS, such as moto. This never talks to AWS itself.
set -euo pipefail

laravel=${1:?Give a Laravel version, such as 13}
store=${2:-aws-ssm}
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
app="acme-$RANDOM$RANDOM"

export XDG_CONFIG_HOME="$work/config" XDG_DATA_HOME="$work/data"
unset SOPS_AGE_KEY SOPS_AGE_KEY_FILE

if [ "$store" != sops ]; then
    export AWS_ENDPOINT_URL=${KEEP_AWS_ENDPOINT:?Set KEEP_AWS_ENDPOINT to a local stand-in for AWS}
    export AWS_ACCESS_KEY_ID=fake AWS_SECRET_ACCESS_KEY=fake
    export AWS_CONFIG_FILE=/dev/null AWS_SHARED_CREDENTIALS_FILE=/dev/null
fi

fail() { echo "FAILED: $*" >&2; exit 1; }

echo "Laravel $laravel with $store in $work"
composer create-project "laravel/laravel:^$laravel" "$work/app" --no-interaction --quiet
cd "$work/app"
composer config repositories.keep "{\"type\": \"path\", \"url\": \"$root\", \"options\": {\"symlink\": false}}"
composer require "stechstudio/keep:@dev" --no-interaction --quiet
php artisan --version

keep=vendor/bin/keep

if [ "$store" = sops ]; then
    git init --quiet
    $keep sops:install
    mkdir -p "$XDG_CONFIG_HOME/sops/age"
    age-keygen -o "$XDG_CONFIG_HOME/sops/age/keys.txt"
    $keep init --app="$app" --store=sops
    git check-ignore .keep/.sops.yaml && fail "git ignores .keep"
else
    composer require aws/aws-sdk-php --no-interaction --quiet
    $keep init --app="$app" --store="$store" --region=us-east-1
    grep -q '"account": "123456789012"' keep.json || fail "init did not find the account"

    $keep access:template > template.json
    php -r 'require "vendor/autoload.php";
        (new Aws\CloudFormation\CloudFormationClient(["region" => "us-east-1"]))->createStack([
            "StackName" => $argv[1], "TemplateBody" => file_get_contents("template.json"), "Capabilities" => ["CAPABILITY_NAMED_IAM"],
        ]);' "keep-$app"
fi

$keep doctor
$keep import .env --env=production --keep-blank --yes

# A new secret, set only on this machine, must stop the deploy and leave the old file alone.
secret=$'line one\nit\'s "two" $HOME #3\\n'
printf '%s\n' "$secret" | $keep set DEPLOY_TEST --env=local
cp .env before.env
if $keep export --env=production --to=.env; then fail "export passed with a missing key"; fi
if $keep check --env=production; then fail "check passed with a missing key"; fi
cmp .env before.env || fail "a failed export changed .env"

printf '%s\n' "$secret" | $keep set DEPLOY_TEST --env=production --yes
$keep check --env=production
if DEPLOY_TEST=other $keep export --env=production --to=.env; then fail "export passed although a variable would win"; fi
$keep export --env=production --to=.env

echo "<?php return ['secret' => env('DEPLOY_TEST')];" > config/deploy-test.php
(umask 077 && php artisan config:cache)
[ "$(ls -l bootstrap/cache/config.php | cut -c1-10)" = "-rw-------" ] || fail "others can read the config cache"
actual=$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("deploy-test.secret");')
[ "$actual" = "$secret" ] || fail "Laravel read a different value"

actual=$($keep run --env=production -- php -r 'echo getenv("DEPLOY_TEST");')
[ "$actual" = "$secret" ] || fail "keep run passed a different value"

echo "Laravel $laravel with $store works."
