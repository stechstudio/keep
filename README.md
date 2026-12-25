# Keep

[![Latest Version on Packagist](https://img.shields.io/packagist/v/stechstudio/keep.svg?style=flat-square&include_prereleases)](https://packagist.org/packages/stechstudio/keep)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)
[![Tests](https://img.shields.io/github/actions/workflow/status/stechstudio/keep/tests.yml?branch=main&style=flat-square)](https://github.com/stechstudio/keep/actions/workflows/tests.yml)

Keep holds your app's secrets in one place and delivers them with each deploy.

- **Set a secret once.** Every server that needs it has it after the next deploy.
- **Never deploy without one.** If a secret is missing, the deploy stops and names it.
- **Decide who opens what.** AWS enforces access to each environment, not Keep.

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

Keep works in any PHP 8.3+ project and is tested with Laravel 12 and 13. It stores secrets in AWS Parameter Store or AWS Secrets Manager.

## Install

```sh
composer require "stechstudio/keep:^1.0@beta" aws/aws-sdk-php
vendor/bin/keep init
```

Then follow the [quick start](docs/guide/index.md).

## Deploy

Add two lines to your deploy script, before the new release goes live:

```sh
vendor/bin/keep export --env=production --to=.env
php artisan config:cache
```

## Guide

- [Quick start](docs/guide/index.md)
- [Access](docs/guide/access.md): who can open each environment
- [Deploying](docs/guide/deploying.md)
- [The project file](docs/guide/project-file.md)
- [Commands](docs/guide/commands.md)

## Status

Version 1.0 is a rewrite and is still in beta. It can't read settings or secrets saved by 1.0.0-beta.8 or earlier. The web UI and interactive shell are being rebuilt and will return before 1.0.0. Encrypted files in git (with SOPS) and Laravel Cloud are planned.

## Contributing

```sh
composer install
composer test
composer analyse
composer format
```

The AWS tests need a local stand-in for AWS. Without one, they are skipped:

```sh
uvx --from 'moto[server]' moto_server -p 5055
KEEP_AWS_ENDPOINT=http://127.0.0.1:5055 composer test
KEEP_AWS_ENDPOINT=http://127.0.0.1:5055 tests/install.sh 13
```

## License

MIT. See [LICENSE.md](LICENSE.md).
