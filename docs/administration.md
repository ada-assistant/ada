# Administration

Accounts are managed from the server console: there is no admin page in the web interface and no
admin role. Every command below runs in the `php` container:

```bash
alias ada-console='docker compose exec php php bin/console'
```

## Users

```bash
ada-console ada:user:list
ada-console ada:user:create someone@example.com --first=Some --last=One
ada-console ada:user:edit someone@example.com --block
ada-console ada:user:delete someone@example.com
```

| Command | What it does |
|---|---|
| `ada:user:list` | Lists the accounts with their token usage for the current month. |
| `ada:user:create <email>` | Creates an account and e-mails its owner a link to choose a password. `--no-email` skips the e-mail and prints a generated password, `--ask-password` lets you type one, `--sso-only` creates an account without password that signs in through an [SSO provider](configuration/config-json.md#sso) only. |
| `ada:user:edit <email>` | `--email`, `--first`, `--last`, `--block` / `--unblock`, `--input-quota`, `--output-quota`, and `--disable-totp` for someone who lost their authenticator app and recovery codes. |
| `ada:user:delete <email>` | Deletes the account with its conversations, memory, tasks, devices and files. Asks for confirmation unless `--force`. |

A user can also delete their own account from their profile. Backups taken before a deletion still
hold the data until they expire.

## Token quotas

Each account has a monthly quota, counted separately for input and output tokens: 1,000,000 each by
default. It resets on the 1st of each month.

```bash
ada-console ada:user:edit someone@example.com --input-quota=5000000 --output-quota=2000000
ada-console ada:user:reset-quota someone@example.com      # start the month again
```

Conversations, scheduled tasks and generated images, audio and videos count, as does turning a
conversation held on a `private` tier into a scheduled task (drafted on that same tier); titles and
memory maintenance do not. A tier's [`quota_multiplier`](configuration/config-json.md#agents) weights what a
turn on that tier costs. Once a quota is spent, the user is told when it resets and no further turn
runs until then.

## Artifacts

An HTML page or a diagram the assistant writes runs in a sandboxed frame: it has no cookie, no
access to the API, no storage, and no network (its Content-Security-Policy allows no request, form,
peer connection or navigation to another site). Two limits remain, which only a separate domain
for artifacts would lift:

- A page that loops forever can freeze the browser tab showing it. Open the conversation without
  `?artifact=…` in its address, then delete the artifact from the library.
- A browser may still resolve a host name the page mentions (`dns-prefetch`), which can carry a few
  characters out. What a page holds is only what the assistant wrote into it.

Exports to PDF, Word and PowerPoint are rendered inside the request, 20 a minute per user at most;
a deck exports up to 200 slides.
