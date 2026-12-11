# Installation

Ada runs with Docker Compose: one published image for the web server and the two workers, and
PostgreSQL for the data and the message queue, all described by one compose file.

## Requirements

- A server with Docker and the compose plugin.
- Ports 80 and 443 reachable from the internet, and a DNS record pointing your host name at the
  server: the web server obtains its TLS certificate by itself.
- An API key for an OpenAI-compatible model provider.

## Get the files

```bash
mkdir -p /srv/ada && cd /srv/ada
curl -fsSLO https://raw.githubusercontent.com/ada-assistant/ada/0.1.0/compose.prod.yaml
curl -fsSL  https://raw.githubusercontent.com/ada-assistant/ada/0.1.0/.env.prod.example -o .env
curl -fsSL  https://raw.githubusercontent.com/ada-assistant/ada/0.1.0/config.example.json -o config.json
chmod 600 .env config.json
```

Nothing else of the repository is needed: the image (`ghcr.io/ada-assistant/ada`) carries the
application and the built web interface.

## Fill in `.env`

| Variable | Value |
|---|---|
| `ADA_VERSION` | The release to run, e.g. `0.1.0`. |
| `ADA_DOMAIN` | Your host name, without scheme, e.g. `ada.example.com`. Passkeys are bound to it: changing it later invalidates every registered passkey. |
| `APP_SECRET` | `openssl rand -hex 32` |
| `MERCURE_JWT_SECRET` | `openssl rand -hex 32` |
| `DB_PASSWORD` | `openssl rand -hex 24` (hexadecimal only: the password goes into a URL). |
| `APP_URL_FROM`, `MAILER_DSN` | The sender address and the [mailer](https://symfony.com/doc/current/mailer.html) that delivers password resets and task results. |

`APP_SECRET` also derives the key that encrypts the secrets Ada stores (calendar addresses, connector
tokens): a database restored without it cannot be read. The optional variables are listed in the
[environment reference](configuration/environment.md).

## Fill in `config.json`

It needs at least one AI platform, one model and one agent tier. Put your provider and key in the
example you downloaded:

```json
{
    "platforms": {
        "mistral": { "base_url": "https://api.mistral.ai", "api_key": "your-mistral-key" }
    },
    "models": {
        "small": { "platform": "mistral", "model": "mistral-small-latest" }
    },
    "agents": {
        "fast": { "model": "small", "label": "Fast", "default": true }
    }
}
```

`base_url` is the host root, **without** `/v1`. Every key is described in the
[`config.json` reference](configuration/config-json.md).

## Start

```bash
docker compose -f compose.prod.yaml up -d
docker compose -f compose.prod.yaml exec php php bin/console ada:user:create you@example.com --first=Your --last=Name --ask-password --no-email
```

The `php` service applies the database migrations before it serves anything, and the two workers start
once it is healthy: the first start takes a minute or two. Open `https://<ADA_DOMAIN>` and sign in.

## Day to day

```bash
docker compose -f compose.prod.yaml logs -f php worker-chat      # follow the logs
docker compose -f compose.prod.yaml restart                      # after editing config.json
docker compose -f compose.prod.yaml exec php php bin/console ada:config:validate
```

`config.json` is read when a container starts: restart after editing it. `ada:config:validate` checks
the file and prints what Ada understood.

## Backup

Four things make an installation: the database, the `media` volume (uploads and generated files),
`.env` (it holds the encryption key) and `config.json`. From the directory of `compose.prod.yaml`:

```bash
day=$(date +%F)

docker compose -f compose.prod.yaml exec -T database pg_dump -U ada ada | gzip > "ada-db-$day.sql.gz"
docker compose -f compose.prod.yaml exec -T php tar czf - -C /srv/app/media . > "ada-media-$day.tar.gz"
cp .env "ada-env-$day" && cp config.json "ada-config-$day.json"
```

To restore on a fresh server, put `compose.prod.yaml`, the saved `.env` and `config.json` in place, then:

```bash
docker compose -f compose.prod.yaml up -d --wait database

gunzip -c ada-db-2026-12-01.sql.gz | docker compose -f compose.prod.yaml exec -T database psql -q -U ada -d ada
docker compose -f compose.prod.yaml up -d
docker compose -f compose.prod.yaml exec -T php tar xzf - -C /srv/app/media < ada-media-2026-12-01.tar.gz
```

A backup taken on an older release restores into a newer one, not the other way round.

## Next

- [Configure](configuration/README.md) the models, the agent tiers, web search and single sign-on.
- [Create accounts and set quotas](administration.md).
- [Connect a machine](cli.md) with the `ada` command-line client.
- [Update](updating.md) when a new release ships.
