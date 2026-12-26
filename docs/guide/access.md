# Access on AWS

AWS decides who can open each environment. Keep has no permission system of its own.

This page is about the two AWS stores. For SOPS, see [Let someone in](./sops.md#let-someone-in).

Each environment has its own encryption key, and `keep access:template` prints policies to go with it. For an app called `acme`:

| Policy | Allows | For |
|---|---|---|
| `keep-acme-production-read` | Read production | Servers |
| `keep-acme-production-manage` | Read, change and delete in production | People |
| `keep-acme-names` | See which names exist, but no values | People, and CI |

Every environment has its own `read` and `manage` policies. AWS can't limit the `names` policy to one app, so it shows the names of all secrets in the account.

With Secrets Manager, `read` also gives access to earlier values that AWS still keeps, so change a leaked secret where it was issued. With Parameter Store, `read` covers current values only.

A policy covers one environment. A server that runs `production-us`, which [extends](./project-file.md#share-values-between-environments) `production`, needs `read` on both.

## A typical team

| Who | Policies |
|---|---|
| Lead | `manage` on every environment |
| Another developer | `names`, and `manage` on local. Add staging if you want. |
| US server | `read` on `production` and `production-us` |
| Canada server | `read` on `production` and `production-ca` |

A developer who can't open production can still ask for a production secret. They set the local value and commit `keep.json`. `keep status` then shows production as missing, and the deploy stops until someone with access sets it.

An administrator of the AWS account can open everything, whatever these policies say.

## Use a different login for each environment

Tell Keep which AWS profile opens which environment on your machine. Create `~/.config/keep/<app>.json`:

```json
{
    "logins": {
        "default": { "aws_profile": "acme-dev" },
        "production": { "aws_profile": "acme-production" }
    }
}
```

An environment without an entry uses its parent's entry, then `default`. Without this file, Keep uses your normal AWS login.

The file lives outside the project, so every copy of the project on your machine shares it. It holds profile names, never keys.

Run `keep doctor` to see what this machine can open and how to fix the rest.

## Protect production from agents and accidents

Use a separate AWS profile for production that expires and needs you to sign in again. When it has expired, Keep prints the command to run. It never signs in for you.

::: warning
A program that runs as you can use any login you have. That includes AI agents. While you're signed in to production, they can read and change production secrets.
:::

Environments marked `protected` also ask you to type their name before you show, change or delete values. This prevents accidents. It isn't a lock: `--yes` skips it, and `export` and `run` don't ask.

## Give a server access

**On EC2:** attach the `read` policies to the server's instance role. You don't need to store anything on the server.

**Anywhere else:** create an AWS user for the server and attach only the `read` policies. Save its access key in `~/.aws/credentials` for the user that deploys:

```ini
[default]
aws_access_key_id = ...
aws_secret_access_key = ...
```

Then run `vendor/bin/keep doctor --env=production` on the server.

## Turn on key rotation

AWS can replace the material inside an encryption key every year. Keep leaves this off, because the first two rotations each add $1 a month to the price of the key. To turn it on, add `"EnableKeyRotation": true` to the `Properties` of each `AWS::KMS::Key` in the template before you deploy it.

This doesn't change your secrets. If someone who has seen a secret leaves, change the secret itself.
