# Keep rewrite: design

Status: approved 2026-12-24 and built 2026-12-25. [What changed while building](#what-changed-while-building) lists where the code differs from the approved text.

## Why

Picture an app on five load-balanced production servers, three in one country and two in another. Adding one production secret means editing five environments by hand.

Keep should hold every secret in one place and deliver it with the next deploy. A lead manages every environment. Other developers manage local, and staging if the lead grants it.

The current code has never been used in a real app. None of it has to survive.

## Goals

- Set a secret once. Every server that needs it has it after the next deploy.
- Stop a deploy that is missing a secret, name the secret, and leave the running release alone (on sites with a folder per release).
- Let the store, not Keep, decide who can open an environment.
- Take a new Laravel 12 or 13 app from `composer require` to a working deploy using only the quick start.
- Support AWS Parameter Store, AWS Secrets Manager, and SOPS files with the same commands.
- Work well for people and for agents.

## Non-goals

- HashiCorp Vault, Infisical, or a service of our own.
- Our own encryption. SOPS does all of it for files in git.
- Reading secrets while the app runs. Keep works at deploy time only.
- Automatic rotation of credentials at third parties.
- Mixing stores within one project.
- Reading settings or secrets written by Keep betas.

## What would make this a failure

- A deploy that succeeds with a secret missing.
- A lock that only Keep's own code enforces, presented as security.
- A secret value in a log, a process list, or shell history.

## Approaches considered

| Approach | Trade-off | Decision |
|---|---|---|
| AWS Parameter Store | AWS enforces and logs access. Needs AWS setup. | **Picked.** The low-cost default. |
| AWS Secrets Manager | The official AWS product. Costs more per secret. | **Picked.** |
| SOPS files in git | No account needed. No access log. Git review is the only guard on writes. | **Picked** as the no-AWS option, in place of anything homemade. |
| Symfony's secrets files | One file per secret and no extra program. But one shared key per environment, a shared list file that still conflicts, and no check that a value belongs to its name. | Rejected for SOPS with one file per secret |
| Our own hosted service | Per-person access without AWS, but someone has to run and secure it. | Rejected |
| Vault or Infisical | Capable, but another product to run or pay for. | Not now |

## Order of work

This is several projects. This document covers steps 1 and 3. Steps 2 and 4 each get a short design of their own.

1. **Core:** data model, access, both AWS stores, commands, deploy.
2. **First real app.** Its rollout plan stays out of this repository.
3. **SOPS and Laravel Cloud.**
4. **Web UI and shell.** Mockups come before the UI is built.

A real app comes before the UI because it proves the deploy path. The old UI and shell are removed in step 1 and return in step 4. Tag 1.0 betas until step 4 is done, then tag 1.0.0. Until then the quick start says `composer require "stechstudio/keep:^1.0@beta"`, because the plain command still installs 0.6.

## How it fits together

### The project file: `keep.json`, in git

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

- `store` is `aws-ssm`, `aws-secrets-manager`, or `sops`.
- `extends` gives an environment one parent. The child's value wins. Only one level is allowed. A child inherits `protected`.
- `deployable: false` marks a parent that exists only to be shared. Export, run and push refuse it.
- `region` can differ per environment, so one country's values can stay in that country. The shared `production` list lives in one region, and both countries read it during a deploy.
- `account` can be set for the project or for one environment. `init` fills it in. Keep checks that a login belongs to that AWS account before reading, so the wrong account shows as "locked", never as "missing".
- `keys` is the full list of names the app expects. A key is required in every deployable environment unless `only` or `optional` says otherwise. Naming a parent in `only` includes its children.
- `plain` only controls masking on screen. Every value is stored encrypted.

`keep set` adds a new name to `keys`, so nobody maintains the list by hand. That gives a restricted developer a way to ask for a production secret: they set the local value, the new name shows up in their pull request, and `keep status` shows production as missing. The deploy stops until the lead sets it.

This replaces templates, vault slugs, namespaces, scopes and workspaces.

### The personal file: `~/.config/keep/<app>.json`, never in git

It says which login opens each environment on this machine.

```json
{
  "logins": {
    "default": { "aws_profile": "acme-dev" },
    "production": { "aws_profile": "acme-production" }
  }
}
```

- It lives outside the project, so every checkout and worktree on a machine shares it.
- An environment without an entry uses its parent's entry, then `default`.
- Without a file, Keep uses the normal AWS or SOPS lookup. That is what a server with an instance role does.
- It holds profile names and key locations, never secret values or keys.

### Code structure

- **Project** reads and edits `keep.json`.
- **Environment** is what every command, the shell and the UI talk to. It merges the parent, finds missing keys, and reads and changes values.
- **Store** has three implementations. Each lists names, reads one environment, applies a set of changes, and reads history. A store knows nothing about parents or required keys.
- **EnvFile** reads and writes `.env` content.

Commands stay thin. Rules live in Environment, so the CLI, shell and UI can't drift apart. Turn AWS and SOPS failures into clear errors inside the store and nowhere else.

## The three stores

Every store keeps one item per key and environment.

| | Parameter Store | Secrets Manager | SOPS |
|---|---|---|---|
| Item | `/acme/production-us/DB_PASSWORD` | `acme/production-us/DB_PASSWORD` | `.keep/production-us/DB_PASSWORD.json` |
| Who can read | Set in AWS | Set in AWS | Whoever holds a key for that environment |
| Who can write | Set in AWS | Set in AWS | Whoever can merge to the branch |
| See names without values | Yes | Yes | Yes, anyone with the repo |
| Access log | Yes | Yes | No |
| Cut someone off | At once | At once | New versions only. Old commits stay readable to them. |
| Two people edit at once | Safe for different keys | Safe for different keys | Safe for different keys |
| Undo a delete | No | For 30 days | From git |
| Cost | $1 a month per environment for its encryption key. Values over 4 KB cost $0.05 a month each. | The same $1, plus $0.40 a month per key and environment | Free |
| Value limit | 4 KB, or 8 KB on the paid tier | 64 KB | None that matters |

### Parameter Store

- Keep environments side by side, never nested. AWS checks a path read against the path requested, not the values returned. If `us` sat under `production`, anyone reading `production` would also get `us` and `ca`.
- Read without recursion.
- Give each environment its own KMS encryption key. This is the real lock. With the default key, any login in the account that can call `GetParameter` can decrypt, and AWS's standard `AmazonSSMManagedInstanceCore` policy allows `GetParameter` on everything.
- Find that key by a fixed alias, `alias/keep/<app>/<environment>`. If it doesn't exist, refuse to write and point to `access:template`. Never fall back to the default key. Secrets Manager follows the same rule.
- Switch to the paid tier only when a value is over 4 KB, and say so.

### Secrets Manager

- Store one secret per key, the way AWS intends. `init` states the cost before you pick this store.
- Read in batches. AWS returns a success status even when single secrets fail, so treat any entry in its error list as a failed read.
- Delete with AWS's normal 30-day recovery period. Setting a deleted key again brings it back first.
- Batch reads and listing can't be limited to one app, so secret names are visible across the account. Values are not.

### SOPS

- Call the `sops` program with `age` keys. Never reimplement its file format.
- Write `.keep/.sops.yaml`, the standard SOPS settings file, so the files also work with plain `sops`.
- Keep one file per secret, holding one name and value. Two branches that change different secrets merge cleanly. When reading, check that the name inside matches the file name, so nobody can swap two files.
- Pass values on standard input, never as arguments.
- Use `sops` from the PATH. Otherwise `keep sops:install` downloads a pinned version and checks it against a checksum shipped with Keep.
- `keep grant <env> <public key>` adds a person. `keep revoke` removes them, re-encrypts, and lists every secret to change, because they have already seen those values.
- **Anyone who can push can replace a production secret without holding its key.** Encrypting needs only public keys. The docs must tell people to require review on `.keep/`.

A throwaway trial with SOPS 3.13.3 confirmed locked-out reads, adding a person, multi-line values, tamper detection, keys from an environment variable or a command, and the warning above. Sixty-two files took about one second to read, and two branches that each added and changed secrets merged without a conflict.

## Access

`keep access:template` prints a CloudFormation template. Keep never changes AWS permissions itself. It prints one template per region, because a template can only create keys in one region, and each holds the policies for its own environments. Deploying it is a required step before the first `set` on an AWS store, and the quick start covers it. For each environment the template holds:

- one encryption key
- a **read** policy, for servers: read that environment and use its encryption key to decrypt
- a **manage** policy, for people: read, write, delete and history

There is also one **names** policy per account, which lets a developer see which names exist but no values. AWS can't limit that permission to one app, so it shows names across the account.

| Who | Policies |
|---|---|
| The lead | manage on everything |
| Another developer | names, plus manage on local, plus staging if granted |
| A server in the US group | read on `production` and `production-us` |
| A server in the Canada group | read on `production` and `production-ca` |

### Production sign-in

Agents run on a developer's machine as that developer, so a standing production login is theirs too.

- **AWS:** use a separate profile for production that needs a sign-in and expires. Keep never signs in for you. When a login has expired, it prints the command to run.
- **SOPS:** a key file on disk is standing access. To get a prompt, set a `key_command` in the personal file that reads the key from a password manager that asks first.
- **Limit:** while a production login is active, agents on that machine can use it. The docs must say so.

Guard rails, which are not locks: Keep masks values unless you pass `--reveal`. In a protected environment, reveal, set, delete and import ask you to type the environment name, or need `--yes`.

## Commands

| Command | What it does |
|---|---|
| `init` | Ask for app name, store and environments, then write `keep.json`. Never take the name `laravel` from `composer.json`. |
| `doctor` | Show which environments this machine can open, and how to fix the ones it can't |
| `status` | Show every key across environments: set, inherited, missing or locked |
| `check` | Exit non-zero if an environment is missing a required key. Needs only names, not values, so it can run in CI before a deploy. |
| `set`, `get`, `show`, `delete` | Work with values. `show` lists one environment. `set` takes the value from a prompt or standard input, never as an argument. |
| `copy`, `diff` | Copy between or compare environments |
| `history`, `restore` | See and bring back earlier values |
| `import` | Load an existing `.env`, reporting anything skipped |
| `export` | Write a `.env` |
| `run` | Run one command with the values set |
| `push` | Send values to Laravel Cloud |
| `access:template` | Print the AWS template |
| `grant`, `revoke`, `sops:install` | SOPS only |

- `status`, `show`, `diff`, `history` and `doctor` accept `--json`. Informational text goes to standard error, so output stays clean.
- `history` for SOPS reads git commits.
- Any failure exits non-zero.

### Blank values

A blank value counts as set only when someone chose it with `set --blank`. `import` lists blank lines and asks whether to keep each one blank. Without a person to ask, it leaves them missing and says so. The AWS stores can't hold an empty value, so they save a marker and turn it back into a blank when reading.

### Deleting

- `delete KEY --env=production` removes the value and keeps the name in `keys`. If the app still requires it, the next deploy stops.
- `delete KEY --everywhere` removes every value and the name.
- `restore` brings back earlier values of a key that still exists. It doesn't promise to undo a delete, because Parameter Store erases the history too. `delete` says so before it asks you to confirm.

## Deploy to servers

Each server's deploy script runs this before the release goes live:

```sh
vendor/bin/keep export --env=production-us --to=.env
php artisan config:cache
```

1. Read the parent and child environments.
2. Stop if a required key is missing, a login fails, or a value can't be written safely. Name the cause and change nothing.
3. Write a temporary file that only the owner can read, then move it into place.

**This needs a separate folder per release.** If a site updates its code in place, a failed check still stops the deploy, but the new code is already live. Those sites should run `keep check` in CI first. The docs must say so.

- **Never write through a link.** If `.env` is a link to a shared file, replace the link. Each release then keeps the values it was deployed with, and a rollback brings back its old values.
- After writing the content, parse it with the same library Laravel uses and compare. Refuse to install a file that reads back differently.
- Names in the store but not in `keys` are written, with a warning.
- `--merge` is for a developer's own `.env`. It adds missing lines, never changes existing ones, and lists any that differ from the shared value. `--take=KEY` accepts the shared value for one key. A line already in the file counts as present.
- Install Keep as a normal dependency, not a dev one, because servers need it.

`keep run -- <command>` applies the same checks.

## Laravel Cloud

**Push is the planned route.** `keep push --env=<environment>` sends values to Cloud, and they go live on the next Cloud deploy. It works with all three stores and leaves no Keep credential on Cloud.

- Name the Cloud app and environment under `cloud` in that environment's `keep.json` entry. Use the login from Laravel's own `cloud` program, so Keep stores no Cloud token.
- Run the same missing-key check first.
- Send values as Cloud environment variables, and stop if they pass Cloud's 25 KB limit.
- Show variables that exist on Cloud but not in Keep. Remove them only when asked.
- Before building, confirm that the Cloud CLI or API accepts a value without putting it in a process argument.

**Reading during the build is not promised.** With SOPS, Cloud could hold one key and unlock the committed file while building. Test these on a throwaway app, before offering it:

1. Do pushed values reach web, queue and scheduler?
2. Are Cloud's own variables and secrets present during the build, when the config is cached?
3. Does Cloud overwrite a `.env` written during the build?
4. Can the build download and run `sops`?

## Testing

- Write tests from scratch. The current export tests pass whatever the exit code is.
- Run one shared set of tests against every store, including the in-memory one used by other tests.
- Test AWS stores against a local AWS stand-in, and SOPS against the real program.
- The stand-in doesn't check permissions. Before a real app uses the policies, test them in a non-production AWS account, including that a server in one group can't read the other group's values.
- Test `.env` output with multi-line keys, quotes, `$`, `#`, spaces and values starting with `-`.
- Install into fresh Laravel 12 and 13 apps in CI and run the quick start.

## Constraints

- PHP 8.3 or later. Works in Laravel 12 and 13 apps.
- No `illuminate/*` dependency. Requiring a specific Laravel version is what blocks the old release from installing on Laravel 13.
- The AWS SDK stays optional. `init` offers to install it when you pick an AWS store.
- From 1.0.0, a plain `composer require stechstudio/keep` must install the new version.

## What changed while building

- **The SOPS settings file is `.keep/.sops.yaml`**, not one at the project root. Keep owns the whole file and writes it as JSON, which is valid YAML, because reading YAML would need another dependency. Plain `sops` reads and edits existing files from anywhere, but creating one means running it inside `.keep/`.
- **`grant` and `revoke` encrypt every value again** with a new data key. SOPS's own `updatekeys` keeps the old one.
- **SOPS 3.11 is the oldest version that works.** Older ones can't read a list of age keys.
- **`restore` takes the version as an argument**, because `--version` already belongs to Symfony.
- **`push --prune` asks even for an environment that isn't protected**, because Cloud has no history. `--yes` answers for a script. `push` also counts a required key as missing if only Cloud has it.
- **`copy` out of a protected environment asks too**, because it hands the value to other people.
- **`export` asks a person before it drops lines that only their file has.** It never asks a script.
- **Automatic key rotation is off in the template**, because each of the first two rotations adds $1 a month.
- **The UI and shell were built without mockups first.** The UI also changes a key's settings and deletes a key everywhere.
- **The UI opens the browser itself only on macOS**, through a private file, so that its token never appears in a list of running programs. Elsewhere it prints the address.
- **The UI proves who it is before the page sends anything.** After Keep stops, another program can get the same port.
- **The UI saves nothing if someone else changed the value first.** It shows their value and asks. AWS has no conditional write, so two people on different computers can still collide within the same moment.
- **A value typed as a secret isn't saved if the key stopped being one meanwhile**, because commands would then show it. The UI asks; `set` and `import` stop.
- **Laravel Cloud IDs have their own settings**, `app_id` and `environment_id`. Anyone can choose a slug that looks like an ID, so Keep never takes one for the other.
- **`export` and `run` don't ask in a protected environment**, because deploys use them.
- **Not tested yet:** real AWS permissions, the four Laravel Cloud questions above, and a real server.

## Left to the builder

Class names and folders, exact wording and output layout, the local AWS stand-in, retry behavior, and how `keep.json` is validated.
