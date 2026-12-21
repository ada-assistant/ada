# Environment variables

The `.env` next to `compose.yaml` holds the deployment settings; the
[installation guide](../installation.md#get-the-files) writes the first one. Apply a change with
`docker compose up -d`.

## Required

| Variable | |
|---|---|
| `ADA_DOMAIN` | The public host name, without scheme, e.g. `ada.example.com`. The one your reverse proxy serves over HTTPS. It must be the host in the address bar: with another one the live updates never connect and no passkey can be added. Passkeys are bound to it: **changing it invalidates every registered passkey**. |
| `APP_SECRET` | `openssl rand -hex 32`. Without an `ADA_ENCRYPTION_KEY` it also derives the key that encrypts the secrets stored in the database: keep a copy with your backups. It signs the queued jobs too: change it while no conversation is running. |
| `MERCURE_JWT_SECRET` | `openssl rand -hex 32`. Signs the tokens of the real-time stream. |
| `DB_PASSWORD` | `openssl rand -hex 24`. Hexadecimal only: the password goes into a URL. |
| `APP_URL_FROM` | The `From:` address of the e-mails Ada sends. |

## Optional

| Variable | Default | |
|---|---|---|
| `ADA_VERSION` | the release of your `compose.yaml` | The release to run, e.g. `x.y.z`. The compose file you download is already pinned to its release, so that an update is your decision; set this to move to another one. |
| `ADA_LOG_LEVEL` | `info` | The lowest level the [logs](../operations.md#logs) keep: `debug`, `info`, `notice`, `warning` or `error`. |
| `ADA_BACKUP_PASSPHRASE` | empty | Encrypts the archives of [`ada:backup:create`](../backup.md#encrypt-the-archive), and is needed to verify or restore them. Not the key of the stored secrets. |
| `ADA_BACKUP_DIR` | `/srv/app/backups` | Where the archives are written: the `backups` volume of `compose.yaml`. |
| `ADA_PORT` | `127.0.0.1:8080` | The host address and port Ada listens on in plain HTTP, for the [reverse proxy](../installation.md#reverse-proxy). A port alone (`8080`) publishes it on every interface, for a proxy on another host: close it in the firewall. |
| `TRUSTED_PROXIES` | `private_ranges` | The addresses whose `X-Forwarded-*` headers Ada believes, comma-separated IPs or CIDRs. The default covers a proxy on the host or the Docker network. |
| `MAILER_DSN` | `null://null` | How e-mails are sent, as a [Symfony Mailer DSN](https://symfony.com/doc/current/mailer.html), e.g. `smtp://user:pass@smtp.example.com:587`. The default sends nothing: no password reset, no welcome e-mail. |
| `APP_LOCALE` | `en` | The default language of the interface: `en` or `fr`. |
| `ADA_ENCRYPTION_KEY` | derived from `APP_SECRET` | A dedicated key for the secrets stored in the database (`openssl rand -hex 32`), so that `APP_SECRET` can change apart from it. Set it before the first start. Changing it later is a [rotation](../administration.md#rotate-the-encryption-key), not an edit. |
| `ADA_ENCRYPTION_KEY_PREVIOUS` | empty | The keys that were current before, comma-separated. They only read: use them during a [rotation](../administration.md#rotate-the-encryption-key), then remove them. |
| `ADA_CONFIG_FILE` | `./config.json` | The path of the `config.json` mounted into the containers. |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` | empty | The key pair of web push notifications. Without it, notifications stay in the interface and e-mail. |
| `SENTRY_DSN` | empty | Reports errors to your Sentry project, those of the server and those of the web interface (the browser sends them to Ada, which forwards them: no extra origin, no DSN in the page). Empty, nothing is sent. Request bodies and user identities are never sent. |

### Readable stack traces for the web interface

The bundles of a release are minified. Each release carries `ada-sourcemaps.tar.gz` (the source maps and the bundles they belong to, tied together by debug IDs, so no release name or URL has to match). To get readable frames for the errors of the web interface, send it to your tracker once per release, for example with [`sentry-cli`](https://docs.sentry.io/cli/):

```bash
mkdir maps && tar -xzf ada-sourcemaps.tar.gz -C maps
SENTRY_URL=https://sentry.example.com SENTRY_AUTH_TOKEN=... SENTRY_ORG=... SENTRY_PROJECT=... \
  sentry-cli sourcemaps upload --release 0.5.1 maps
```

The source maps are never served by Ada.

Generate the web push keys once, then paste them in `.env`:

```bash
docker compose exec php php bin/console ada:generate-vapid-keys
```
