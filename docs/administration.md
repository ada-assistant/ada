# Administration

An instance is run by its administrators, from the web interface: account menu → **Administration**.
The same account commands exist in the server console, for the first administrator, for scripts and
for the day the interface cannot be reached.

## Administrators

An administrator manages the accounts and the [configuration of the instance](configuration/README.md)
(providers, models, tiers, single sign-on, messaging apps, limits). The role gives no access to what
an account holds: conversations, memory, files and connectors stay their owner's, and nobody can sign
in as someone else.

The first administrator is named from the console, at creation or afterwards:

```bash
docker compose exec php php bin/console ada:user:create you@example.com --admin --ask-password --no-email
docker compose exec php php bin/console ada:user:edit you@example.com --admin
```

The others are named from the Users page, or with the same option (`--no-admin` takes the role away).

- Giving or taking the role signs the account out everywhere: it signs in again with its new rights.
- Every change made in Administration asks for the password or a passkey again when the last sign-in
  is more than fifteen minutes old.
- The last administrator who can sign in cannot lose the role, be blocked or be deleted: give the role
  to someone else first. From the interface, an administrator cannot block, demote or delete their own
  account either (an account is deleted by its owner from their profile).

## Users

The **Users** page lists the accounts with their token usage of the month, and filters them (active,
blocked, administrators).

- **New user** creates the account and e-mails its owner a link to choose a password: an administrator
  never sets someone's password. If the e-mail cannot be sent, the page says so.
- An account's page edits its name, e-mail address, role and [quotas](#token-quotas), starts its month
  again, blocks or unblocks it, and removes its authenticator app for someone who lost their phone and
  their recovery codes (the account is told). A new e-mail address signs the account out everywhere:
  it is where a password reset goes.
- **Block** closes the account's sessions at once and deletes nothing. **Delete** removes the account
  with its conversations, memory, tasks, devices and files, once its e-mail address was typed.

The same from the console, where every command below runs in the `php` container:

```bash
alias ada-console='docker compose exec php php bin/console'
ada-console ada:user:list
ada-console ada:user:create someone@example.com --first=Some --last=One
ada-console ada:user:edit someone@example.com --block
ada-console ada:user:delete someone@example.com
```

| Command | What it does |
|---|---|
| `ada:user:list` | Lists the accounts with their role and their token usage for the current month. |
| `ada:user:create <email>` | Creates an account and e-mails its owner a link to choose a password. `--admin` makes it an administrator, `--no-email` skips the e-mail and prints a generated password, `--ask-password` lets you type one, `--sso-only` creates an account without password that signs in through an [SSO provider](configuration/instance.md#sso) only. |
| `ada:user:edit <email>` | `--email`, `--first`, `--last`, `--admin` / `--no-admin`, `--block` / `--unblock`, `--input-quota`, `--output-quota`, and `--disable-totp` for someone who lost their authenticator app and recovery codes. |
| `ada:user:delete <email>` | Deletes the account with its conversations, memory, tasks, devices and files. Asks for confirmation unless `--force`. |

A user can also delete their own account from their profile. Backups taken before a deletion still
hold the data until they expire.

## Token quotas

Each account has a monthly quota, counted separately for input and output tokens: 5,000,000 in and
1,000,000 out by default. It resets on the 1st of each month.

Both are set on the account's page, which also starts the month again; from the console:

```bash
ada-console ada:user:edit someone@example.com --input-quota=5000000 --output-quota=2000000
ada-console ada:user:reset-quota someone@example.com      # start the month again
```

Conversations, scheduled tasks and generated images, audio and videos count, as does turning a
conversation held on a `private` tier into a scheduled task (drafted on that same tier); titles and
memory maintenance do not. A tier's [`quota_multiplier`](configuration/instance.md#agents) weights what a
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

## Rotate the encryption key

The secrets Ada keeps in its database (the configuration of the instance with its provider keys, calendar and feed
addresses, connector tokens, authenticator secrets) are
encrypted with `ADA_ENCRYPTION_KEY`, or with a key derived from `APP_SECRET` when it is not set. Changing the key in
`.env` alone makes them unreadable: Ada keeps a ring of keys, the current one writes and the previous ones only read.

1. [Back up](installation.md#backup).
2. In `.env`, put the new key in `ADA_ENCRYPTION_KEY` (`openssl rand -hex 32`) and the one it replaces in
   `ADA_ENCRYPTION_KEY_PREVIOUS`. An installation that never set `ADA_ENCRYPTION_KEY` was using `APP_SECRET`: that is
   the value to put in `ADA_ENCRYPTION_KEY_PREVIOUS`, and `APP_SECRET` itself stays as it is.
3. `docker compose up -d`. This recreates the four containers: all of them must run with the same ring, or a worker
   could not read what the web server writes.
4. Look at what is stored, and what a rotation would change:

   ```bash
   docker compose exec php php bin/console ada:secrets:status
   docker compose exec php php bin/console ada:secrets:rotate --dry-run
   ```

5. `docker compose exec php php bin/console ada:secrets:rotate` re-encrypts every value with the current key. It can
   be run again if it is interrupted; a value that changed while it ran is left for the next pass. A value that no key
   of the ring reads is reported by table and id, never erased, and the command fails.
6. Wait twenty minutes: a job queued before the rotation carries data written with the old key. Then check that the
   `failed` queue holds no `RunScheduledTask` (`docker compose exec php php bin/console messenger:failed:show`).
7. `ada:secrets:status` now warns that the previous key encrypts nothing. Remove it from
   `ADA_ENCRYPTION_KEY_PREVIOUS` and run `docker compose up -d` again.

Without this last step the old key keeps its power to read. Re-encrypting does not revoke a key that leaked: after a
compromise, also renew what the database held at the source (provider keys, client secrets and bot tokens typed in
Administration, connector tokens, calendar and feed addresses).
`APP_SECRET` itself, which signs the queued jobs and the "remember me" cookies, is changed apart, while no conversation
is running; it does not affect the stored secrets once `ADA_ENCRYPTION_KEY` is set.
