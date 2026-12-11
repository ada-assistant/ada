# Environment variables

The `.env` next to `compose.prod.yaml` holds the deployment settings; start from
[`.env.prod.example`](../../.env.prod.example). Apply a change with
`docker compose -f compose.prod.yaml up -d`.

## Required

| Variable | |
|---|---|
| `ADA_DOMAIN` | The public host name, without scheme, e.g. `ada.example.com`. The web server obtains its certificate for it and passkeys are bound to it: **changing it invalidates every registered passkey**. |
| `APP_SECRET` | `openssl rand -hex 32`. It also derives the key that encrypts the secrets stored in the database: keep a copy with your backups. |
| `MERCURE_JWT_SECRET` | `openssl rand -hex 32`. Signs the tokens of the real-time stream. |
| `DB_PASSWORD` | `openssl rand -hex 24`. Hexadecimal only: the password goes into a URL. |
| `APP_URL_FROM` | The `From:` address of the e-mails Ada sends. |

## Optional

| Variable | Default | |
|---|---|---|
| `ADA_VERSION` | `latest` | The release to run, e.g. `0.1.0`. Pin it, so that an update is your decision. |
| `MAILER_DSN` | `null://null` | How e-mails are sent, as a [Symfony Mailer DSN](https://symfony.com/doc/current/mailer.html), e.g. `smtp://user:pass@smtp.example.com:587`. The default sends nothing: no password reset, no welcome e-mail. |
| `APP_LOCALE` | `en` | The default language of the interface: `en` or `fr`. |
| `ADA_ENCRYPTION_KEY` | derived from `APP_SECRET` | A dedicated key for the secrets stored in the database, to rotate `APP_SECRET` apart from it. Set it before the first start: data encrypted with one key is not readable with another. |
| `ADA_CONFIG_FILE` | `./config.json` | The path of the `config.json` mounted into the containers. |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` | empty | The key pair of web push notifications. Without it, notifications stay in the interface and e-mail. |
| `SENTRY_DSN` | empty | Reports errors to your Sentry project. Empty, nothing is sent. Request bodies and user identities are never sent. |

Generate the web push keys once, then paste them in `.env`:

```bash
docker compose -f compose.prod.yaml exec php php bin/console ada:generate-vapid-keys
```
