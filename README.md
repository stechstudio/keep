# Keep

[![Latest Version on Packagist](https://img.shields.io/packagist/v/stechstudio/keep.svg?style=flat-square&include_prereleases)](https://packagist.org/packages/stechstudio/keep)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)
[![Tests](https://img.shields.io/github/actions/workflow/status/stechstudio/keep/tests.yml?branch=main&style=flat-square)](https://github.com/stechstudio/keep/actions/workflows/tests.yml)

Keep holds your app's secrets in one place and delivers them with each deploy.

- **Set a secret once.** Every server that needs it has it after the next deploy.
- **Never deploy without one.** If a secret is missing, the deploy stops and names it.
- **Decide who opens what.** AWS or SOPS enforces access to each environment, not Keep.
- **Work the way you like.** Use the command line, an interactive shell, or a web page that runs only on your computer.

```console
$ keep status
+---------------+-------+------------+---------------+---------------+
| Key           | local | production | production-us | production-ca |
+---------------+-------+------------+---------------+---------------+
| APP_KEY       | set   | set        | inherited     | inherited     |
| DB_PASSWORD   | set   | -          | set           | set           |
| STRIPE_SECRET | set   | -          | missing       | missing       |
+---------------+-------+------------+---------------+---------------+
```

Keep works in any PHP 8.3+ project and is tested with Laravel 12 and 13. It stores secrets in AWS Parameter Store, AWS Secrets Manager, or encrypted files in git (with [SOPS](https://getsops.io)).

## Install

```sh
composer require "stechstudio/keep:^1.0@beta" aws/aws-sdk-php
vendor/bin/keep init
```

Then follow the [quick start](docs/guide/index.md). For encrypted files in git, leave out `aws/aws-sdk-php` and follow [this page](docs/guide/sops.md).

## See everything

`vendor/bin/keep ui` opens a page on your computer:

![A table of keys by environment. Some are set, some come from the production environment, and two are missing.](docs/public/ui.png)

## Deploy

Add two lines to your deploy script, before the new release goes live:

```sh
vendor/bin/keep export --env=production --to=.env
(umask 077 && php artisan config:cache)
```

On Laravel Cloud, run `vendor/bin/keep push --env=production` before you deploy.

## Guide

- [Quick start](docs/guide/index.md)
- [Access on AWS](docs/guide/access.md): who can open each environment
- [Encrypted files in git](docs/guide/sops.md)
- [Deploying](docs/guide/deploying.md)
- [Laravel Cloud](docs/guide/laravel-cloud.md)
- [Web UI and shell](docs/guide/ui.md)
- [The project file](docs/guide/project-file.md)
- [Commands](docs/guide/commands.md)

## Status

Version 1.0 is a rewrite and is still in beta. It can't read settings or secrets saved by 1.0.0-beta.8 or earlier.

The tests use a local stand-in for AWS and a copy of Laravel Cloud's API. Neither has been tried against the real service yet.

## Contributing

```sh
composer install
composer test
composer analyse
composer format
```

The AWS tests need a local stand-in for AWS, and the SOPS tests need `sops` and `age`. Without them, those tests are skipped:

```sh
uvx --from 'moto[server]' moto_server -p 5055
KEEP_AWS_ENDPOINT=http://127.0.0.1:5055 composer test
KEEP_AWS_ENDPOINT=http://127.0.0.1:5055 tests/install.sh 13 aws-ssm
tests/install.sh 13 sops
```

## License

MIT. See [LICENSE.md](LICENSE.md).
