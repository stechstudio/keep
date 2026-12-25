# Quick start

This takes a Laravel app from nothing to a deploy that delivers its secrets.

Keep can store secrets in AWS or in [encrypted files in git](./sops.md). This page uses AWS.

You need PHP 8.3 or later, an AWS account, and the [AWS command line tool](https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html). For steps 2 to 4, sign in to AWS with a login that can manage access and encryption keys.

## 1. Install Keep

```sh
composer require "stechstudio/keep:^1.0@beta" aws/aws-sdk-php
```

Install it as a normal dependency, not with `--dev`. Your servers need it too.

## 2. Set up the project

```sh
vendor/bin/keep init
```

Keep asks for a name, a store, a region and your environments, then writes `keep.json`. Commit that file. It holds names and settings, never secrets.

### Choose a store

| | Parameter Store | Secrets Manager |
|---|---|---|
| Cost for each environment | About $1 a month | About $1 a month |
| Cost for each secret in it | Free up to 4 KB, then $0.05 a month | About $0.40 a month |
| Largest value | 8 KB | 64 KB |
| Undo a delete | No | In AWS, for 30 days |

The $1 pays for the environment's own encryption key. If you're not sure, choose Parameter Store. For [encrypted files in git](./sops.md), which are free, follow that page instead of steps 2 and 3.

## 3. Create the encryption keys and access policies

Keep never changes access in AWS itself. It prints a template, and you deploy it:

```sh
vendor/bin/keep access:template > keep-us-east-1.json
aws cloudformation deploy --stack-name keep-acme --template-file keep-us-east-1.json \
  --region us-east-1 --capabilities CAPABILITY_NAMED_IAM
```

`access:template` prints the exact deploy command for your project. If your environments use several regions or accounts, deploy one template for each.

Then check that you can open every environment:

```sh
vendor/bin/keep doctor
```

## 4. Load your secrets

```sh
vendor/bin/keep import .env --env=local
```

To load production, copy its `.env` file to your machine, import it, then delete the copy:

```sh
vendor/bin/keep import /path/to/production.env --env=production --dry-run
vendor/bin/keep import /path/to/production.env --env=production
```

Keep asks about blank lines, because a blank often means a forgotten value. Use `--keep-blank` to store them all as blank.

See what is set and what is missing:

```sh
vendor/bin/keep status
```

A name that only one environment has shows as missing in the others. Set it there, or edit `keep.json` to say [where the app needs it](./project-file.md#keys).

Commit `keep.json` again. It now lists every name your app expects.

To do the same in your browser, run `vendor/bin/keep ui`.

## 5. Deploy

If you use Laravel Cloud, follow [its own page](./laravel-cloud.md) instead of this step.

Let your servers read production. On EC2, attach the policy `keep-acme-production-read` to the server's instance role. For other servers, see [Give a server access](./access.md#give-a-server-access).

Then add this to your deploy script, after `composer install` and before the new release goes live:

```sh
vendor/bin/keep export --env=production --to=.env
(umask 077 && php artisan config:cache)
```

Run it as the user that PHP runs as. Both commands write a file with your secrets in it, and only that user can read them.

If your site updates its code in one folder, read [Sites without a folder for each release](./deploying.md#sites-without-a-folder-for-each-release) first.

## Add a secret later

```sh
vendor/bin/keep set STRIPE_SECRET --env=local
vendor/bin/keep set STRIPE_SECRET --env=production
```

Keep asks for the value, so it never lands in your shell history. The first command adds the name to `keep.json`. Commit that with the code that uses the secret. The next deploy delivers it, or stops if you forgot production.
