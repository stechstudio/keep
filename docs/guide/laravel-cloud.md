# Laravel Cloud

Laravel Cloud sets environment variables itself, so there is no `.env` file to write. `keep push` sends your values to Cloud instead. It works with every store, and Cloud never needs a login to it.

::: warning
This is new. It's tested against a copy of Cloud's API, not against Cloud itself. Try it on an app that doesn't matter first.
:::

## Connect an environment

Name the Cloud app and environment in `keep.json`:

```json
"production": {
    "protected": true,
    "cloud": { "app": "acme", "environment": "production" }
}
```

Then sign in with Laravel's [Cloud CLI](https://github.com/laravel/cloud-cli):

```sh
cloud auth
```

Keep uses that login and doesn't save it anywhere else. In CI, set `LARAVEL_CLOUD_TOKEN` instead. If you use several organizations, put the app's ID in `keep.json` instead of its name. `push` shows the ID.

## Send the values

```sh
vendor/bin/keep push --env=production --dry-run
vendor/bin/keep push --env=production
```

The first command only shows which app gets the values and which keys would change. The second sends them, and then checks that Cloud stored them correctly. If a required key is missing, `push` stops and changes nothing.

Cloud uses the new values from the next deploy, so push before you deploy.

## Move from Cloud to Keep

`push` never removes a variable that only Cloud has. It lists them instead. Add the ones you need with `keep set`, and then remove the rest:

```sh
vendor/bin/keep push --env=production --prune
```

Keep asks before it removes anything, because Cloud can't bring it back. In a script, `--yes` answers for you, so run it with `--dry-run` first. Keep sends and checks the new values before it removes the old ones.

Cloud holds at most 25 KB of variables for one environment. If you have more, `push` stops and changes nothing.
