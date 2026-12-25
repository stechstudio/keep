# Encrypted files in git

If you don't want an AWS account, keep your secrets in the repository as encrypted files. Keep uses [SOPS](https://getsops.io) for all the encryption, with [age](https://github.com/FiloSottile/age) keys. It costs nothing.

Everybody has a key pair. The public key encrypts, and you share it freely. The private key opens files, and it never leaves its machine.

## Compared with AWS

| | SOPS | AWS |
|---|---|---|
| Who can read a secret | Whoever has a private key for that environment | Set in AWS |
| Who can change a secret | **Whoever can push to your branch** | Set in AWS |
| Record of who read what | No | Yes |
| Remove someone's access | From new versions only. They can still open old commits. | At once |
| Undo a delete | From git | Secrets Manager only |

::: warning Require a review for changes in `.keep/`
Encrypting needs only public keys, which are in the repository. Anyone who can push can replace a production secret, even one they can't read. On GitHub, use a [CODEOWNERS file](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/about-code-owners) and require a review from code owners.
:::

## Set it up

1. Install Keep and the `sops` program. Use SOPS 3.11 or later from your package manager, or let Keep download it on macOS and Linux:

   ```sh
   composer require "stechstudio/keep:^1.0@beta"
   vendor/bin/keep sops:install
   ```

2. Install `age`, then create your key:

   ::: code-group
   ```sh [macOS]
   mkdir -p "$HOME/Library/Application Support/sops/age"
   age-keygen -o "$HOME/Library/Application Support/sops/age/keys.txt"
   ```
   ```sh [Linux]
   mkdir -p ~/.config/sops/age
   age-keygen -o ~/.config/sops/age/keys.txt
   ```
   :::

   Back this file up in a password manager. If you lose the only key, you lose the secrets.

3. Create the project file, load your secrets, and commit:

   ```sh
   vendor/bin/keep init --store=sops
   vendor/bin/keep import .env --env=local
   git add keep.json .keep
   git commit -m "Add Keep"
   ```

Each secret is one file, such as `.keep/production/DB_PASSWORD.json`. Two branches that change different secrets merge without a conflict. The list of who can open each environment is in `.keep/.sops.yaml`.

File names aren't encrypted. Neither are blank values, so anyone with the repository can see that a secret is blank.

## Let someone in

They create a key as above and send you the public one, which starts with `age1`. You run:

```sh
vendor/bin/keep grant local age1… --name=sam
vendor/bin/keep grant staging age1… --name=sam
```

Commit the change. Keep encrypts every value in those environments again, so you must be able to open them yourself.

Servers work the same way. Create a key on each server, or one for each group of servers, and grant it the environments it deploys. An environment that [extends](./project-file.md#share-values-between-environments) another needs both.

`keep doctor` lists who can open each environment. Run `keep check` in CI: it needs no key, and it fails if a merge brought back a file that someone you removed can open.

## Remove someone

```sh
vendor/bin/keep revoke staging sam
```

They can't open anything you commit from now on, but earlier commits still open with their key. Keep lists every value they could read. Change each one where it was issued, then run `keep set`.

## Ask for your key each time

A key file is always open, to you and to every program you run. For production, keep the key in a password manager that asks you first. Create `~/.config/keep/<app>.json`:

```json
{
    "logins": {
        "production": {
            "key_command": "op read op://Private/acme-production/key"
        }
    }
}
```

Keep runs this command when it needs the key, and never saves what it prints. To use another key file instead, set `key_file`.

## Use the files without Keep

They are ordinary SOPS files. This works from anywhere:

```sh
sops decrypt .keep/local/DB_PASSWORD.json
sops edit .keep/local/DB_PASSWORD.json
```

To create a file with `sops`, run it inside `.keep/`, where it finds its settings.
