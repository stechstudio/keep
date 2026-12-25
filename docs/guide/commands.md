# Commands

Run each command as `vendor/bin/keep <command>`. Add `--help` to see every option.

Choose an environment with `--env`, or set `KEEP_ENV` to stop repeating it. In a protected environment, commands that show or change values ask you to type its name. Scripts must pass `--yes` instead.

Every command exits with an error code when it fails. Messages go to standard error, so you can safely pipe the output.

## Set up

| Command | What it does |
|---|---|
| `init` | Create `keep.json` |
| `access:template` | Print the AWS template with the encryption keys and access policies |
| `doctor` | Show which environments this machine can open, and how to fix the rest |

## Work with values

| Command | What it does |
|---|---|
| `set KEY --env=local` | Set a value. Keep asks for it, or you can pipe it in. |
| `get KEY --env=local` | Show one value. It's hidden unless you add `--reveal`. |
| `show --env=local` | Show every key and where its value comes from. Add `--reveal` to see values. |
| `delete KEY --env=local` | Delete a value. The app still expects the key. |
| `delete KEY --everywhere` | Delete the key from every environment and from `keep.json` |
| `copy KEY --from=local --to=staging` | Copy a value |
| `history KEY --env=local` | Show earlier values |
| `restore KEY 3 --env=local` | Bring back version 3 |

`set` never takes the value as an argument, because your shell would save it in its history. To set a value from a file, such as a private key:

```sh
vendor/bin/keep set PASSPORT_PRIVATE_KEY --env=production --yes < private.key
```

`set` also takes `--blank` for an empty value. When you add a new key, use `--plain`, `--optional` or `--only=ENV` to choose its [settings](./project-file.md#keys).

Parameter Store erases a key's history when you delete its value, so you can't bring it back.

## Compare

| Command | What it does |
|---|---|
| `status` | Show which keys are set, inherited, missing or locked in every environment |
| `diff staging production` | List the keys that differ, without showing values |
| `check --env=production` | Fail if a required key is missing |

## Deliver

| Command | What it does |
|---|---|
| `export --env=production --to=.env` | Write a `.env` file |
| `run --env=local -- php artisan serve` | Run a program with the values set |
| `import .env --env=local` | Load a `.env` file |

`import` skips keys that already have a value. Add `--overwrite` to replace them, or `--dry-run` to see what would happen first.

### Update your own `.env`

`export` replaces the whole file, which is right for a server. On your own machine, add `--merge` to pick up new secrets and keep your own lines:

```sh
vendor/bin/keep export --env=local --to=.env --merge
```

Keep lists any value that differs from yours. To accept the shared one, add `--take=KEY`.

## Use Keep from scripts

`status`, `show`, `diff`, `history` and `doctor` accept `--json`. `show` and `history` hide values there too, unless you add `--reveal`.
