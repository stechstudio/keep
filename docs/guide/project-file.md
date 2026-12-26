# The project file

`keep.json` lists your environments and the names your app expects. Commit it. It never holds secret values.

```json
{
    "app": "acme",
    "store": "aws-ssm",
    "region": "us-east-1",
    "account": "123456789012",
    "environments": {
        "local": {},
        "staging": {},
        "production": { "protected": true, "deployable": false },
        "production-us": { "extends": "production" },
        "production-ca": { "extends": "production", "region": "ca-central-1" }
    },
    "keys": {
        "APP_NAME": { "plain": true },
        "STRIPE_SECRET": {},
        "NEW_API_KEY": { "only": ["production"] },
        "DEBUG_TOKEN": { "optional": true }
    }
}
```

| Setting | Meaning |
|---|---|
| `app` | Part of every secret's name in the store. If you change it, Keep no longer finds your secrets. |
| `store` | `aws-ssm` for Parameter Store, `aws-secrets-manager`, or `sops` for [encrypted files in git](./sops.md) |
| `region` | The AWS region. Not used with SOPS. |
| `account` | The AWS account ID. Not used with SOPS. Keep refuses a login from any other account. |

## Environments

| Setting | Meaning |
|---|---|
| `extends` | Take values from another environment |
| `deployable` | `false` if the environment only exists to share values. You can't export or run it. |
| `protected` | Ask before showing or changing values. An environment is also protected if its parent is. |
| `region`, `account` | Use a different region or account for this environment |
| `cloud` | The [Laravel Cloud](./laravel-cloud.md) app and environment that `keep push` sends values to |

After you add an environment, give people access to it. On AWS, run `keep access:template` and deploy the template again. With SOPS, run `keep grant`.

### Share values between environments

In the example above, `production-us` and `production-ca` take every value from `production`. Set a shared secret once in `production`. Set a value in `production-us` to use a different one there.

An environment can have one parent, and a parent can't have a parent of its own.

Each environment's values stay in its own region. In the example, the shared `production` values are stored in the US, and the Canadian servers read them during a deploy. To keep a value in Canada, set it in `production-ca`.

## Keys

The app needs every key listed here in every deployable environment, unless you say otherwise:

| Setting | Meaning |
|---|---|
| `only` | Expect the key only in these environments, and the ones that extend them |
| `optional` | Don't stop a deploy when the key has no value |
| `plain` | Not a secret, so show the value on screen. It's still stored encrypted. |

`keep set` and `keep import` add new names for you. `keys` must always be there, even as `{}`, because without it Keep couldn't tell that something is missing.
