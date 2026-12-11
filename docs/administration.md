# Administration

Accounts are managed from the server console: there is no admin page in the web interface and no
admin role. Every command below runs in the `php` container:

```bash
alias ada-console='docker compose -f compose.prod.yaml exec php php bin/console'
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

Conversations, scheduled tasks and generated images, audio and videos count; titles and memory
maintenance do not. A tier's [`quota_multiplier`](configuration/config-json.md#agents) weights what a
turn on that tier costs. Once a quota is spent, the user is told when it resets and no further turn
runs until then.
