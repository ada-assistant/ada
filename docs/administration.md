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

Each account has a monthly quota, counted separately for input and output tokens: 5,000,000 in and
1,000,000 out by default. It resets on the 1st of each month.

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

## Rotate the encryption key

The secrets Ada keeps in its database (calendar and feed addresses, connector tokens, authenticator secrets) are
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
compromise, also renew what the database held at the source (connector tokens, calendar and feed addresses).
`APP_SECRET` itself, which signs the queued jobs and the "remember me" cookies, is changed apart, while no conversation
is running; it does not affect the stored secrets once `ADA_ENCRYPTION_KEY` is set.
