# Deploying

Run this in your deploy script, before the new release goes live:

```sh
vendor/bin/keep export --env=production --to=.env
php artisan config:cache
```

`export` checks everything first. If a required secret is missing, the login fails, or a value can't be written safely, it exits with an error, names the cause, and leaves the old `.env` file as it was. Make sure your script stops when a command fails. In a shell script, put `set -e` at the top.

The new `.env` file replaces the old one. Lines that only the old file had are gone, so import anything you still need first.

A changed secret goes live with the next deploy, not before.

## Sites with a folder for each release

Use this setup if you can. A failed export stops the deploy while the old release keeps running.

If `.env` in the new release is a link to a shared file, Keep replaces the link with a real file and doesn't touch the shared one. Each release keeps the values it was deployed with, so a rollback also brings back the old values.

## Sites without a folder for each release

If your site updates its code in one folder, a failed export still stops the deploy, but the new code is already live. Check before you deploy instead, for example in CI:

```sh
vendor/bin/keep check --env=production
```

`check` fails if a required secret is missing. It reads names, not values, so CI needs only the `names` policy.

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

If you cache your configuration, Laravel saves the values in `bootstrap/cache/config.php`.

## Laravel Cloud

Laravel Cloud has no `.env` file to write. Send your values to it with [`keep push`](./laravel-cloud.md).
