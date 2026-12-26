# Web UI and shell

## Web UI

```sh
vendor/bin/keep ui
```

This opens a page in your browser on macOS. On other systems, open the address it prints. Press Ctrl+C in the terminal to stop it.

![A table of keys by environment. Some are set, some come from the production environment, and two are missing.](/ui.png)

Choose a cell to show, change or delete a value, or to bring back an earlier one. Choose a key's name to change its [settings](./project-file.md#keys) or delete it everywhere. Values stay hidden until you ask for them.

To set a value in a protected environment, or even to see it, type the environment's name first.

### Is it safe?

- Only your computer can reach the page.
- The address holds a random token, and Keep refuses to do anything without it. **Don't share the address**, because it works with your logins until you stop Keep.
- The page loads nothing from the internet and saves no values in the browser.

If someone else changes a value while you have it open, Keep saves nothing. It shows you their value and lets you choose. The same goes if the key stopped being a secret, because commands would then show what you save. AWS can't check and save in one step, so if two people save within the same moment from different computers or copies of the project, the later one wins. On Windows, that can also happen between two terminals. The [history](./commands.md) keeps both.

The page can do what you can do in the terminal, and no more. If you can't open production there, you can't open it here.

## Shell

If you prefer the terminal but not typing `--env` each time, stay in one environment:

```console
$ vendor/bin/keep shell --env=local
acme/local> set STRIPE_SECRET
acme/local> show
acme/local> use staging
acme/staging> get STRIPE_SECRET --reveal
acme/staging> exit
```

Press Tab to complete commands, keys and environments. Type `help` to list the commands. The up arrow never brings back a `set` line, in case someone typed a value in it.

The shell also keeps your logins open, so a password manager asks once and not for every command.

## Completion in your own shell

`keep` can complete commands, keys and environments in Bash, Zsh and Fish too. To set it up, run:

```sh
vendor/bin/keep completion --help
```
