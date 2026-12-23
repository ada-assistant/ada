# Administration

An instance is run by its administrators, from the web interface: account menu → **Administration**.
The server console only creates the first of them.

## Administrators

An administrator manages the accounts and the [configuration of the instance](configuration/README.md)
(providers, models, tiers, single sign-on, messaging apps, limits). The role gives no access to what
an account holds: conversations, memory, files and connectors stay their owner's, and nobody can sign
in as someone else.

The first administrator is created from the browser, at the address the `php` service prints at start while the
instance has no account (see [Installation](installation.md#start)), or from the console, which deals with no other
account:

```bash
docker compose exec php php bin/console ada:admin:create you@example.com --ask-password --no-email
```

Without `--no-email` the account is mailed a link to choose its password; without `--ask-password`
(or `--password`) and without the mail, a generated password is printed. `--first` and `--last` set
the name. Given the address of an account that already exists, the command makes it an administrator
and changes nothing else: this is also the way back in when no administrator can sign in any more.

Every other account, and the other administrators, are managed from the Users page.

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
  it is where a password reset goes. For 24 hours after an administrator changed it from this page, no
  reset link is sent: the owner, told at the previous address, has that long to react.
- **Block** closes the account's sessions at once and deletes nothing: its tasks stop running (their
  webhook URLs answer as if they did not exist) and no notification leaves for it. **Delete** removes the account
  with its conversations, memory, tasks, devices and files, once its e-mail address was typed.

A user can also delete their own account from their profile. Backups taken before a deletion still
hold the data until they expire.

## Security alerts

Ada tells an account's owner, in their inbox and by e-mail, when:

- their password changes, from the profile or from a reset link;
- their e-mail address changes, by them or by an administrator: the e-mail goes to the **previous** address;
- someone signs in from a browser the account has never used (a private window or cleared cookies count; the account's
  first sign-in, a remember-me return and a confirmation of one's identity do not). Browsers are told apart by an
  `ada_browser` cookie, forgotten after a password reset, a change of password or e-mail address and "sign out other
  sessions" (the browser that did it stays known), and at most one such alert
  is sent every five minutes per account;
- a terminal (the `ada` CLI) is linked to the account;
- an administrator removes their authenticator app.

Nobody can turn these off, and a blocked account receives none. E-mails need a
[`MAILER_DSN`](configuration/environment.md): with the default `null://null`, only the inbox is written. The browser
and truncated IP address they quote come from the request, so behind a reverse proxy check
[`TRUSTED_PROXIES`](configuration/environment.md).

## Audit journal

**Administration → Audit** says who did what: it lists the events newest first, filtered by outcome, category, e-mail
and dates, and **Export CSV** downloads what the filters select (100,000 lines at most). Exporting is itself recorded.
Each account also reads its own lines under **Profile → Security → Security activity**: what it did and what was done
to it. When somebody else acted, the page only says "An administrator", without their address or IP. The other way
round, the journal tells an administrator that an account linked a terminal, a connector or a passkey or approved a
tool call, never the name the account gave it, the tool or the conversation: those show on the account's own page only.

Recorded: sign-ins (refused ones, and a password accepted that still awaits the code of an authenticator app), sign-outs, password, e-mail, authenticator app, passkey and single sign-on
changes, closed sessions, terminals, messaging accounts, connectors, tool calls approved or refused, memory exports,
and what an administrator does to accounts, to the configuration, to the journal (export) and to the data (restored
backup).

Never recorded: messages, memory, files, the arguments of a tool call, the value of a setting, or an identifier typed
at the sign-in page that matches no account. A signed-in browser coming back on its "remember me" cookie is not a new
line. Refused sign-ins stop being written past 30 per 10 minutes from one network, counted apart for each account they
aim at, so the table cannot be filled from outside and attempts on a real account cannot be drowned.

- **Retention**: one year, then a nightly purge. `advanced.audit.retention_days` sets it (30 to 3650).
- **IP addresses** are kept whole. Turn off `advanced.audit.store_ip` to keep them truncated. Behind a reverse proxy,
  check [`TRUSTED_PROXIES`](configuration/environment.md), or every line shows the proxy.
- **Deleted accounts**: their lines stay, with the e-mail address they had, until the retention removes them.

A line that cannot be written is logged on the `audit` channel and never blocks the act itself.

## Token quotas

Each account has a monthly quota, counted separately for input and output tokens: 5,000,000 in and
1,000,000 out by default. It resets on the 1st of each month.

Both are set on the account's page, which also starts the month again. The quota a new account starts
with is set in **Administration → Advanced** ([`advanced.quota`](configuration/instance.md#advancedusage-and-advancedquota));
existing accounts keep theirs.

Conversations, scheduled tasks, sub-tasks and generated images, audio and videos count, as does
turning a conversation held on a `private` tier into a scheduled task (drafted on that same tier);
titles and memory maintenance do not. A tier's [`quota_multiplier`](configuration/instance.md#agents)
weights what a turn on that tier costs. Once a quota is spent, the user is told when it resets and no
further turn runs until then. An account is also warned once a month, in its inbox and by its
notification channels, when it passes 80% of either side.

## Usage and costs

**Administration → Usage** shows who consumed what over a period, grouped by account, model, tier,
origin, day or month, and exports it as CSV. An account's page shows its last six months, and each
user finds their own previous months under **Profile → Usage**.

Everything is in this history, including what the quota does not count: tiers with a
`quota_multiplier` of `0`, and titles and memory maintenance, which are shown as the instance's own.
Tokens are the ones the provider reports; a call that reports none is not there. The history starts
with the version that introduced it: the month in progress is taken over from the quota counters,
without a model.

Costs are **estimates** from the [`price`](configuration/instance.md#price) written on each model:
no volume discounts, no tiers, no provider fees. A price applies to the calls made after it is saved.

The lines of a deleted account stay, without a name. The history is kept 24 months by default
([`advanced.usage`](configuration/instance.md#advancedusage-and-advancedquota)).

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
