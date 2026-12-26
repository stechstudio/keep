# SOPS, Laravel Cloud, shell and web UI: plan

> **For agentic workers:** use superpowers:executing-plans to work through this task by task.

**Goal:** finish steps 3 and 4 of the rewrite: SOPS files, `push` to Laravel Cloud, the interactive shell, and the web UI.

**Architecture:** SOPS is a third `Store`, tested with the same contract as the others. The shell and the UI are new ways to reach `Environment`, so the rules stay in one place. The Cloud client and the UI server use only what PHP ships with.

**Spec:** `docs/superpowers/specs/2026-12-24-keep-rewrite-design.md`

## Global constraints

- PHP 8.3 or later. No `illuminate/*` dependency and no new runtime dependency.
- Never put a value in a process argument, a log, an error message or a URL.
- Fail when something can't be read. Never report it as missing.
- Test SOPS against the real program and Cloud against a local fake. Never contact AWS or Laravel Cloud.

## Decisions the design left open

### SOPS

- **Keep everything in `.keep/`.** `.keep/<environment>/<KEY>.json` holds the values and `.keep/.sops.yaml` holds who can open each environment. A project may already have a `.sops.yaml` at its root, and one folder is easier to put under required review.
- **`.keep/.sops.yaml` is the only list of people.** It is written as JSON, which is valid YAML, so SOPS reads it and Keep needs no YAML library. SOPS ignores the extra `people` entry that gives each key a name.
- **The encrypted content is `{"name": "production/DB_PASSWORD", "value": "…"}`.** Keep checks the name, so a file moved to another key or environment is refused.
- **`grant` and `revoke` encrypt every value again** with a new data key. SOPS's own `updatekeys` keeps the old data key, which a removed person may have. Both commands can be run again safely, which also repairs files merged from an older branch.
- **Remove `SOPS_*` recipient variables** from the program's surroundings. `SOPS_AGE_RECIPIENTS` silently overrides the config.
- **Keep runs `key_command` once** and hands the key to SOPS in memory. SOPS would run it for every file.
- **Never print SOPS's own error text.** It can contain a value. Use its exit code: 128 means locked.
- `history` shows the working file, then git commits, leaving out commits that didn't change the value. A version encrypted before someone was given access shows as unreadable instead of failing the command.
- Refuse a key that differs from an existing one only by upper or lower case. macOS would overwrite the file.

### Laravel Cloud

- Call the API directly with PHP's own HTTP support. The `cloud` program can only send one variable per run.
- Find the login in `LARAVEL_CLOUD_TOKEN`, then in the file Laravel's `cloud` program writes. Never save it.
- After sending, read the variables back and compare. Fail and name the keys if any differ.

### Shell

- `use <environment>` sets `KEEP_ENV` for this process, so every command works unchanged.
- Build a new `Keep` for each command, so a changed `keep.json` is noticed. Keep the store factory, so a login is unlocked once.

### Web UI

- `keep ui` runs one small server of our own. PHP's built-in server forgets everything between requests, so it would ask a password manager for the key every time.
- Listen on `127.0.0.1` only. Refuse any other `Host`, which stops a website from reaching it through DNS.
- Put a random token after `#` in the address, where browsers never send it. The page sends it in a header, so there are no cookies to abuse.
- Send names and states first. Send a value only when someone asks to see that one.
- The server, not the page, enforces typing the name of a protected environment.
- Plain HTML, CSS and JavaScript with no build step, so people can read what handles their secrets.

## Review focus

1. A deploy key that opens the child environment but not its parent: name the parent.
2. A `.keep/` merged from two branches where one added a person: `doctor` names the files that person can't open.
3. Cloud accepts the request but stores something different: fail and name the key.
4. A browser opens a connection and sends nothing: other requests still work.
5. Two people edit in the UI at once: the later save must not hide that the value changed.

## Tasks

### 1. SOPS store

`src/Stores/Sops/Program.php`, `Recipients.php`, `src/Stores/SopsStore.php`, `StoreFactories.php`; `Machine`, `Project`, `Version`.

- [x] `StoreContract` passes for `sops` with the real program
- [x] Tests: locked, tampered, swapped between keys and between environments, plaintext file, name differing by case, `SOPS_AGE_RECIPIENTS` set, key from a command run once, no git, history across commits and deletion
- [x] Commit

### 2. SOPS commands

`grant`, `revoke`, `sops:install`; `init`, `doctor`, `delete`, `access:template`.

- [x] Tests for each command, including the last person can't be removed, a revoked person can't open new files, a wrong checksum installs nothing
- [x] `tests/install.sh` works with `sops`
- [x] Commit

### 3. Push to Laravel Cloud

`src/Cloud/Client.php`, `src/Cloud/Push.php`, `src/Commands/PushCommand.php`.

- [x] Tests against a fake: adds, changes, leaves alone, removes only with `--prune`, stops over 25,000 bytes, missing key sends nothing, wrong login, rate limit, read-back mismatch, no value in output
- [x] Commit

### 4. Shell

`src/Commands/ShellCommand.php`, `src/Shell/*`.

- [x] Tests: `use`, an unknown environment, a failing command doesn't end the shell, completion for commands, environments, keys and options, quotes, end of input
- [x] Check by hand in a real terminal
- [x] Commit

### 5. Web UI

`src/Commands/UiCommand.php`, `src/Ui/*`, `resources/ui/*`.

- [x] Server tests: token, `Host`, methods, limits, idle connections
- [x] API tests: no value in any listing, reveal, set, delete, history, restore, protected confirmation
- [x] Test in a real browser at desktop and phone widths, in light and dark, by keyboard
- [x] Commit

### 6. Finish

- [x] README, guide, design and CI match what was built
- [x] Whole suite on PHP 8.3 to 8.5 with oldest and newest dependencies, `install.sh` for every store, docs build
- [x] Review of all the work, then fix what holds up. The review covered everything once and the UI, shell and Cloud fixes once more. Still open: an independent check of the core and store fixes, and of the last UI, shell and Cloud fixes.
