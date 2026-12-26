# Deploying

Run this in your deploy script, before the new release goes live:

```sh
vendor/bin/keep export --env=production --to=.env
(umask 077 && php artisan config:cache)
```

`export` checks everything first. If a required secret is missing, the login fails, or a value can't be written safely, it exits with an error, names the cause, and leaves the old `.env` file as it was. Make sure your script stops when a command fails. In a shell script, put `set -e` at the top.

The new `.env` file replaces the old one. Lines that only the old file had are gone, so import anything you still need first.

A changed secret goes live with the next deploy, not before.

Run both commands as the user that PHP runs as. `config:cache` copies your secrets into `bootstrap/cache/config.php`. By default, every user on the server can read that file. `umask 077` limits it to its owner, as Keep does for `.env`.

## When Laravel sees another value

An environment variable wins over a line in `.env`. If one is set with another value where you run `export`, Keep names it and stops. For `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_SESSION_TOKEN` and `AWS_PROFILE` it only warns, because Keep's own login may need them. If your app has its own values for these, unset them after `export` and before `config:cache`. Keep can't see variables that are set elsewhere, such as in your PHP-FPM or container settings, so check those yourself.

Laravel's `env()` also changes a few values. `true`, `false`, `null` and `empty` become PHP values, and quotes around a whole value disappear.

## Sites with a folder for each release

Use this setup if you can. A failed export stops the deploy while the old release keeps running.

If `.env` in the new release is a link to a shared file, Keep replaces the link with a real file and doesn't touch the shared one. Each release keeps the values it was deployed with, so a rollback also brings back the old values.

## Sites without a folder for each release

If your site updates its code in one folder, a failed export still stops the deploy, but the new code is already live. Check before you deploy instead, for example in CI:

```sh
vendor/bin/keep check --env=production
```

`check` fails if a required secret is missing, or if a stored name can't be an environment variable. It reads names, not values, so CI needs only the `names` policy. With SOPS it needs no key at all, and it also fails if a file is encrypted for someone who isn't on the list.

## Several servers

Use the same line on every server. If groups of servers need different values, give each group its own environment and [share the rest](./project-file.md#share-values-between-environments):

```sh
vendor/bin/keep export --env=production-us --to=.env
```

## Without a file

`run` starts one program with the values set and writes nothing to disk:

```sh
vendor/bin/keep run --env=production -- php artisan queue:work
```

It makes the same checks as `export`.

If you cache your configuration, Laravel still saves the values in `bootstrap/cache/config.php`.

## Laravel Cloud

Laravel Cloud has no `.env` file to write. Send your values to it with [`keep push`](./laravel-cloud.md).
