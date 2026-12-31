# Ada CLI

`ada` is the command-line client of an Ada server. It connects a machine to your account and lends the
assistant tools scoped to the directory you run it in: reading and searching files, editing them and
running shell commands, with your approval. macOS and Linux only.

## Installing

```bash
curl -fsSL https://github.com/ada-assistant/ada/releases/latest/download/install.sh | sh
```

The script picks the binary of your OS and architecture, checks it against the release's `SHA256SUMS`
and puts `ada` in `~/.local/bin`, without `sudo`. No PHP is needed.

| Variable | Default | What it does |
|---|---|---|
| `ADA_VERSION` | the release the script came with | Installs another version, e.g. `ADA_VERSION=x.y.z`. |
| `ADA_INSTALL_DIR` | `~/.local/bin` | The directory `ada` is installed in. |

### By hand

Each [release](https://github.com/ada-assistant/ada/releases) carries these files:

| Asset | For |
|---|---|
| `ada-macos-aarch64` | Apple silicon Macs |
| `ada-macos-x86_64` | Intel Macs |
| `ada-linux-x86_64` | Linux, x86-64 (static) |
| `ada-linux-aarch64` | Linux, ARM64 (static) |
| `ada.phar` | anywhere with PHP ≥ 8.6 and the `sodium` and `fileinfo` extensions |
| `SHA256SUMS` | the checksums of all of them |

```bash
sha256sum -c --ignore-missing SHA256SUMS   # shasum -a 256 -c --ignore-missing SHA256SUMS on macOS
chmod +x ada-linux-x86_64
mv ada-linux-x86_64 ~/.local/bin/ada
```

### Platform notes

- **macOS**: a binary downloaded with a browser is quarantined by Gatekeeper
  (`xattr -d com.apple.quarantine ada-macos-aarch64` lifts it). `curl` and `install.sh` do not quarantine.
- **Linux**: shell commands run inside [bubblewrap](https://github.com/containers/bubblewrap). Without
  `bwrap` on the `PATH` the assistant gets no shell tools: `apt install bubblewrap`.
- **Windows**: not supported; use WSL and the Linux binary.

`ada --doctor` checks that the machine can run `ada` and names the sandbox it found.

### Updating

```bash
ada --update
```

It downloads the latest release from GitHub, checks it against `SHA256SUMS` and replaces the binary in
place; nothing is touched when the checksum differs or the directory is not writable. The CLI is
released with the server under the same version: update both together.

When the chat opens, `ada` asks GitHub at most once a day whether a newer release exists and says so
in its banner. `ADA_NO_UPDATE_CHECK=1` or the `update_check` [setting](#settings) turns that off.

### Shell completion

```bash
eval "$(ada --completion bash)"                               # ~/.bashrc
eval "$(ada --completion zsh)"                                # ~/.zshrc, after compinit
ada --completion fish > ~/.config/fish/completions/ada.fish   # fish
```

## Connecting a device

Run `ada`, then type `/login`:

```
$ ada
✗ Not connected · Type /login to connect this device
> /login
No server configured. Enter your Ada server URL (e.g. https://ada.example.org):
> https://ada.example.org
```

The CLI shows a URL and a code, and opens the URL in your browser. Sign in, check the device name shown
and approve it. Approving needs a sign-in less than 15 minutes old.

The token the CLI receives opens `/api/cli/*` only, expires after 90 days without use, and is revoked
from **Profile → Devices** in the web interface or with `/logout` in the chat. It is stored encrypted
in `~/.config/ada/credentials.json` (`$XDG_CONFIG_HOME/ada/` when set).

`ada` only talks HTTPS, except to `localhost`.

### Without a terminal

A machine with no terminal (CI, a headless server) cannot run the login. Give it the server and a token:

```bash
export ADA_SERVER=https://ada.example.org
export ADA_TOKEN=ada_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
ada -p "why do the tests fail?"
```

`ADA_TOKEN` takes priority over the stored credentials.

| Variable | What it does |
|---|---|
| `ADA_SERVER` | The server URL, instead of the one asked by `/login`. |
| `ADA_TOKEN` | A device token, instead of the stored credentials. |
| `ADA_NO_UPDATE_CHECK` | `1` skips the daily lookup of a newer release. |
| `ADA_TLS_INSECURE` | `1` skips the certificate check, with a warning on every run. For a development server with a self-signed certificate only. |

## The `ada` command

There is no sub-command: what follows `ada` is a prompt.

| You run | It does |
|---|---|
| `ada` | Opens the chat in the current directory. |
| `ada "explain this repo"` | Opens the chat and sends that first message. |
| `ada -p "summarize"` | Prints one answer on stdout and exits (see [Scripting](#scripting)). |
| `ada -c`, `--continue` | Reopens the most recent conversation started in this directory. |
| `ada -r <uuid>`, `--resume <uuid>` | Reopens a conversation by its id. |
| `ada -m <tier>`, `--model <tier>` | Starts the conversation on that tier. |
| `ada --doctor` | Checks that this machine can run `ada`, then exits. |
| `ada --update` | Replaces this `ada` with the latest release, then exits. |
| `ada --completion <shell>` | Prints the completion script for `bash`, `zsh` or `fish`. |
| `ada --help`, `ada --version` | Usage, version. |

| Option | What it does |
|---|---|
| `--root=<path>` | Works in that directory instead of the current one. |
| `--allow-home` | Accepts `$HOME` as the root. |
| `--read-only`, `--no-read-only` | A session that can read anywhere on the machine and write nothing, for this run. |
| `--no-sandbox` | Runs approved shell commands without the OS sandbox, with your full privileges. Every command then asks first, the ones that only read included. |
| `--attach <file>` | Sends a file with the first message (repeatable). |
| `--tools`, `--allow`, `--allow-edits`, `--allow-moves`, `--allow-network`, `--output`, `--max-turn-seconds` | See [Scripting](#scripting). |

Exit codes: `0` success, `1` failure (not connected, refused, timeout, an error from the assistant, no
answer), `2` invalid usage, `130` interrupted (Ctrl+C or a `kill` under `-p`: the turn is stopped on the
server too).

The directory `ada` starts in is the only one the assistant can read, write or run commands in. A
`.env`, a key or a credential file stays out of reach even there (a model such as `.env.example` or
`.env.dist` is readable), and shell commands run in an OS sandbox (`sandbox-exec` on macOS, `bwrap` on
Linux) with no network unless you approve it. Inside it git reads the repository's own config unless
that file holds a credential (a token in a remote URL, an `extraheader`), and never writes it. Package
managers (npm, yarn, bun, Composer, pip, uv, Go, Cargo, Gradle) keep their downloads in a cache of `ada`'s
own, one per project, under `~/.cache/ada/packages/` (`$XDG_CACHE_HOME/ada/` when set): their usual caches
are in your home directory, which a sandboxed command cannot reach. Installing still needs the network,
which you approve.

## The chat

Type a message and press **Enter**; **Shift+Enter** adds a line break. A tool that changes a file or
runs a command shows an approval card first. A message sent while the assistant is still working waits
and leaves when the turn ends; **Esc** stops the turn and hands it back.

| Command | What it does |
|---|---|
| `/login [server]`, `/logout` | Connects or disconnects this device. |
| `/status` | Shows the connection, the tier and the workspace. |
| `/model [tier]` | Switches the tier, and its reasoning mode, for your next message; with a name, without the picker. |
| `/new`, `/resume [uuid]` | Starts a conversation, or reopens one of this device (the ones of this directory first). |
| `/attach <path>` | Sends a file with your next message; `/attach clear` drops the waiting files. |
| `/plan` | Toggles plan mode: the assistant explores and proposes a plan before editing (also **Shift+Tab**). |
| `/diff [ada] [--staged]` | Shows the uncommitted changes; `ada` keeps only the files `ada` changed. |
| `/undo` | Reverts the files `ada` changed since your last message. |
| `/hooks [approve\|revoke]` | Lists the hooks; approves or turns off the project's. |
| `/mcp [approve\|revoke\|restart <name>]` | Lists the local MCP servers; approves the project's, or starts one again. |
| `/compact` | Folds the older messages into a summary to free room in the context. |
| `/share`, `/unshare` | Lets the web app list and read this conversation, or takes it back. See [What the web app sees](#what-the-web-app-sees). |
| `/init` | Asks the assistant to explore the project and write its `AGENTS.md`. |
| `/remember <note>` | Adds a note to the project's `AGENTS.md`, read at the start of every conversation there. |
| `/tasks` | Lists the commands running in the background, reads their output or stops them. |
| `/permissions` | Reviews and revokes what `ada` may do without asking. |
| `/config` | Opens the [settings](#settings). |
| `/doctor` | Runs the checks of `ada --doctor`. |
| `/clear`, `/help`, `/quit` | Clears the transcript, lists the commands, exits. |

A line starting with `!` runs the rest as a shell command in the sandbox (`!git status`); `!!` lets it
reach the network.

| Key | Does |
|---|---|
| **↑** / **↓** | Recalls the messages you sent before. |
| **Ctrl+R** | Searches them. |
| **Esc** | Closes a panel, interrupts a turn or the command it is running, or clears the input. |
| **Ctrl+C** | Stops a response; twice on an empty input to quit. |
| **Ctrl+L** | Clears the transcript. |
| **Tab** | Completes a command name. |

### Instructions and custom commands

| File | What it does |
|---|---|
| `AGENTS.md` or `CLAUDE.md` at the project root | The project's instructions, sent when a conversation starts. |
| `AGENTS.md` or `CLAUDE.md` in a sub-folder | The instructions of that folder. Ada receives them with the first file it reads or changes there. |
| `~/.config/ada/AGENTS.md` | Your own instructions, for every project. |
| `.agents/skills/<name>/SKILL.md` (or `.claude/skills/`) | A playbook for one kind of task. Its `description` (front matter) is sent when a conversation starts; Ada reads the file when the task calls for it. |
| `.agents/commands/<name>.md` | A `/name` command for this project. |
| `~/.config/ada/commands/<name>.md` | A `/name` command for every project. |

In an instruction file, a line holding only `@docs/conventions.md` is replaced by that file (`.md`,
`.mdc` or `.txt`, inside the project). `/init` asks Ada to explore the project and write its `AGENTS.md`;
`/remember <note>` adds a line under its `## Notes` heading, for the conversations to come.

A skill gives Ada know-how, never a new permission: it is a file of the project like any other.

```markdown
---
description: "Cut a release: changelog, version, tag"
---
1. Run `make changelog`…
```

A command file is a prompt, with an optional `description` in its front matter; `$ARGUMENTS` stands for
what follows the command:

```markdown
---
description: Review the diff and propose a commit message
---
Read the uncommitted changes, then propose a commit message. Focus: $ARGUMENTS
```

### What the web app sees

A terminal is closed off from the rest of your account, in both directions, until you say otherwise:

- **A conversation of the terminal is the terminal's.** The web app does not list it, cannot open it by its
  address and receives nothing of it while it runs. `/share` shows it there, read-only; `/unshare` takes it
  back. `/status` and `/resume` say which ones are shared.
- **What the terminal waits for is decided in the terminal.** A shared conversation shows a pending approval
  in the web app, without any button: neither an approval nor a stop is accepted from a browser.
- **The connectors of your account stay out of the terminal.** Open one from its page in the web app
  (**Terminal**, off by default, asked with a recent sign-in): a project you work on may hold text written to
  steer the assistant, and a connector acts with your account.
- **Memory, instructions and past conversations of the web app are never read by the terminal.**
- A terminal conversation is deleted from the server 30 days after its last activity, shared or not
  ([`advanced.device.conversation_retention_days`](configuration/instance.md#advanceddevice)).

### Local MCP servers

The connectors of your account live on the server, and reach the terminal only once
[opened to it](#what-the-web-app-sees). A tool that only exists on your machine (a
development database, an internal tool speaking MCP over its standard input and output) is declared in
`~/.config/ada/mcp.json`, or by a project in `.agents/mcp.json`:

```json
{
  "servers": {
    "db": { "command": "npx", "args": ["-y", "some-mcp-server"], "env": { "DSN": "postgres://localhost/dev" }, "network": true }
  }
}
```

- Each server is started with `ada`, **in the sandbox**: it writes only in the project, does not see your
  home directory, and reaches the network only with `"network": true`. A server that needs more than that
  (Docker, a browser) will not work here.
- Its tools are offered to the assistant as `x_<server>_<tool>`, 40 at most. **Every call asks you**; "Approve
  all its calls" remembers one tool until you quit.
- **A project's servers are not started until you approve the file**: `/mcp` shows what they run and with which `env`,
  `/mcp approve` accepts the file as `/mcp` last showed it (they start the next time `ada` does), and any change to it asks
  again. `/mcp restart <name>` starts a server again.
- `env` is given as written; no variable of yours is expanded into it. Only programs are supported, not a
  server reached at an address: declare that one as a connector of your account.
- Not offered with `-p` or in a read-only session.

### Hooks

A hook is a command of yours that runs around what the assistant does. `~/.config/ada/hooks.json` holds
yours; a project may ship its own in `.agents/hooks.json`.

```json
{
  "before_tool": [{ "tools": ["shell_run"], "run": "scripts/guard.sh" }],
  "after_tool": [{ "tools": ["fs_edit", "fs_write"], "run": "vendor/bin/php-cs-fixer fix \"$ADA_HOOK_PATH\"" }],
  "turn_end": [{ "run": "say done" }]
}
```

| Event | What it does |
|---|---|
| `before_tool` | A non-zero exit refuses the call; what the hook printed is given to the assistant. |
| `after_tool` | Runs after a call that went through; what it printed is added to the result, so the assistant sees what a formatter changed. `/undo` still reverts the file. |
| `turn_end` | Runs when a turn is over (10 seconds at most). |

`tools` names the tools a hook applies to; without it, all of them. A hook runs like a command of the
assistant: in the sandbox (even with `--no-sandbox`), without network, from the project folder, 30 seconds
at most, and never past the time the server waits for the call (`advanced.device.call_timeout`, 60 seconds
by default; a tool of a local MCP server is held to the same limit). It reads the
call from variables, never from its command line: `ADA_HOOK_TOOL`, `ADA_HOOK_PATH` (the first path of the
call), `ADA_HOOK_PATHS` (one per line), `ADA_HOOK_COMMAND` (a shell command) and `ADA_HOOK_ARGUMENTS`
(the arguments, as JSON). Quote them: `"$ADA_HOOK_PATH"`.

**A project's hooks do nothing until you approve them**: `/hooks` shows them, `/hooks approve` accepts the
file as `/hooks` last showed it (a file that changed in between is shown again instead), and any change to it asks again; `/hooks revoke` turns them off. When the file changes or
goes away while `ada` runs, its `before_tool` hooks as you approved them keep applying until you approve or
revoke: the assistant cannot turn a guard off by rewriting it. An edit under `.agents/` always shows its
card, whatever you approved for the session. A hook can refuse a call or
add to its result, never allow what would have been refused. Where no sandbox is available, hooks do not
run and a tool guarded by a `before_tool` hook is refused.

### GitHub and GitLab

When the project's git remote is on GitHub or GitLab (self-hosted included) and `gh` or `glab` is
installed, the assistant can work with the remote repository. Sign in once, in your own terminal:
`gh auth login` or `glab auth login`. `ada --doctor` says which repository was found.

| What | Asks first |
|---|---|
| Read pull requests (merge requests), their comments and diff, issues, CI runs (pipelines) and job logs; wait for CI to finish | No |
| Open, edit, comment or merge a pull request; open or comment an issue; rerun CI | Yes, each time, with the text shown as it will be published |
| `git push` (the current branch, never forced), `git fetch`, `git pull` (fast-forward only) | Yes, each time |

These go through `gh` / `glab` and git with your own sign-in, outside the sandbox, because the
sandbox hides your credentials: `gh`, `glab` or `git push` typed by the assistant in a shell command
cannot authenticate. Only the repository of the project's remote is reachable, the repository's git
hooks do not run on these transfers, and a transfer is refused when the repository's own git config
names a command, a proxy or a rewritten URL. Under `ada -p --tools` only the reading is available.

## Scripting

```bash
ada -p "what does this repository do?"
git diff | ada -p "review this diff"
ada -p -c "and the tests?"
```

`ada -p` runs one turn and prints the answer on stdout. The message is the argument, the piped input,
or both. When the message is given as an argument, an input left open with nothing in it (a CI runner's)
is waited for two seconds, then ignored. No local tool is offered unless a flag allows it:

| Flag | What it allows |
|---|---|
| `--tools` | The read-only tools: listing, reading and searching files. |
| `--allow "<command words>"` | The shell commands starting with those words, e.g. `--allow "composer test"`, `--allow "npm run build"`, `--allow "php bin/console cache:clear"` or `--allow "vendor/bin/phpunit"` (repeatable). Needs the OS sandbox. Refused for `rm`, `sudo`, `curl`, an interpreter running anything but a script of the project, and the like. |
| `--allow-network` | Lets the commands given with `--allow` reach the network. |
| `--allow-edits` | Writing and editing files. |
| `--allow-moves` | Moving and renaming files, when nothing is overwritten. |

A deletion is never pre-approved. Anything else the assistant asks for is refused, and stderr says
which flag would allow it; after ten refusals the run stops. The permissions saved from the chat are
ignored.

```bash
ada -p "run the tests and fix the failing one" --allow "composer test" --allow-edits
```

`-p` gives up on a turn after 180 seconds; `--max-turn-seconds <n>` (up to 3600) waits longer. A turn
it gives up on is stopped on the server.

### JSON output

`--output json` prints one object instead of the answer:

```json
{ "status": "ok", "answer": "…", "error": null,
  "conversation": { "uuid": "…", "model": "fast" },
  "steps": [ { "tool": "fs_read", "target": "src/A.php", "ok": true, "summary": "42 lines", "duration_ms": 12 } ],
  "approvals": [ { "tool": "shell_run", "target": "composer test", "decision": "approved", "reason": "pre-approved by `composer test …`" } ],
  "usage": { "prompt_tokens": 2500, "completion_tokens": 50, "cached_tokens": 1000, "context_tokens": 1530 } }
```

`status` is `ok`, `error` or `timeout`. The `uuid` chains runs:
`ada -p -r "$(… | jq -r .conversation.uuid)" "and now?"`.

`--output stream-json` prints one object per line while the turn runs. Each has a `type` and a `ts`
(Unix seconds); fields are only ever added.

| `type` | Says | Fields |
|---|---|---|
| `init` | The turn was sent. | `conversation {uuid, model}`, `version` |
| `text` | More of the answer. | `stream_id`, `text`; `replace: true` when `text` is the whole answer again |
| `tool` | A local tool call. | `phase` (`started`, `ended`), `tool`, `target`, then `ok`, `summary`, `duration_ms` |
| `step` | What the server did itself. | `stream_id`, `steps[] {tool, label, detail, started_at, ended_at, ok}` |
| `approval` | A call was approved or refused by the flags. | `tool`, `target`, `decision`, `reason` |
| `connection` | The event stream dropped or came back. | `state` |
| `error` | The assistant reported an error. | `message` |
| `result` | The last line: the object of `--output json`. | |

## Settings

`/config` opens the settings panel. The values live in `~/.config/ada/config.json`, which `ada`
writes itself.

| Key | Default | What it does |
|---|---|---|
| `default_tier` | the server's | The tier of a new conversation. |
| `notifications` | `all` | Desktop notifications: `prompts` when an approval or a question waits, `all` also when a long turn ends, `off`. Unless `off`, `ada` also tells the terminal whether it is working, waiting for you or done (OSC 7501), for the terminals and multiplexers that show it per tab. |
| `bell` | `off` | Rings the terminal bell along with a notification. |
| `audit_log` | `on` | Keeps a trail of every tool call in `~/.local/state/ada/audit.jsonl`: the tool, a hash of its arguments and the outcome, never a content. |
| `input_lines` | `6` | Visible lines of the message box before it scrolls. |
| `read_only` | `off` | Makes `--read-only` the default, from the next start. |
| `block_tools_on_public_tier` | `on` | Refuses every local tool call while the tier is not [private](configuration/instance.md#privacy). |
| `update_check` | `on` | The daily lookup of a newer release. |

## Local policy

What `ada` refuses by itself (secret files, `sudo`, `rm -rf /`, a pipe into a shell…) cannot be
loosened, only extended, in `~/.config/ada/policy.json`:

```json
{
  "deny": ["*.secret", "config/database.yml"],
  "deny_commands": ["terraform destroy", "kubectl delete"],
  "allow_commands": ["git ", "npm ", "composer "]
}
```

| Key | What it does |
|---|---|
| `deny` | More paths the assistant can neither read nor write: glob patterns matched against a file's name or its path from the root. |
| `deny_commands` | More refused commands: any command line containing one of these strings. |
| `allow_commands` | Once set, only the command lines starting with one of these entries are offered for approval, and a chained command is refused. |

A `policy.json` that is not valid JSON stops `ada` from starting.
