# Installation

Ada runs with Docker Compose: one published image for the web server and the two workers, and
PostgreSQL for the data and the message queue, all described by one compose file.

## Requirements

- A server with Docker and the compose plugin.
- A reverse proxy that terminates TLS for your host name (Caddy, nginx, Traefik, …): Ada serves
  plain HTTP and leaves the certificates to it. See [Reverse proxy](#reverse-proxy).
- An API key for an OpenAI-compatible model provider.

## Get the files

Download the compose file and a starting `config.json`, and write a `.env` next to them:

```bash
mkdir -p /srv/ada && cd /srv/ada
curl -fsSLO https://raw.githubusercontent.com/ada-assistant/ada/0.1.0/compose.prod.yaml
curl -fsSL  https://raw.githubusercontent.com/ada-assistant/ada/0.1.0/config.example.json -o config.json
cat > .env <<EOF
ADA_VERSION=0.1.0
ADA_DOMAIN=ada.example.com
APP_URL_FROM=ada@example.com
APP_SECRET=$(openssl rand -hex 32)
MERCURE_JWT_SECRET=$(openssl rand -hex 32)
DB_PASSWORD=$(openssl rand -hex 24)
EOF
chmod 600 .env config.json
```

Nothing else of the repository is needed: the image (`ghcr.io/ada-assistant/ada`) carries the
application and the built web interface.

Two values in `.env` are yours to set: `ADA_DOMAIN`, the public host name without scheme (passkeys are
bound to it: changing it later invalidates every registered passkey), and `APP_URL_FROM`, the sender
address of the e-mails. The three secrets are generated as the file is written. Keep `.env` with your
backups: `APP_SECRET` also derives the key that encrypts the secrets Ada stores (calendar addresses,
connector tokens), and a database restored without it cannot be read.

Compose refuses to start without these. The file also reads these, all optional:

| Variable | Default | What it does |
|---|---|---|
| `ADA_PORT` | `8080` | The host port Ada listens on, for the reverse proxy. `127.0.0.1:8080` keeps it off the network. |
| `MAILER_DSN` | `null://null` | The [mailer](https://symfony.com/doc/current/mailer.html) that delivers password resets and task results. The default sends nothing. |
| `APP_LOCALE` | `en` | The default language of the interface: `en` or `fr`. |

The [environment reference](configuration/environment.md) lists the others.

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
once it is healthy: the first start takes a minute or two. Ada now answers in plain HTTP on port 8080:
point your reverse proxy at it, then open `https://<ADA_DOMAIN>` and sign in.

## Reverse proxy

Ada expects to be reached as `https://<ADA_DOMAIN>`, through a proxy that terminates TLS and forwards
to `ADA_PORT`. With Caddy, which obtains the certificate by itself:

```caddyfile
ada.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

With nginx:

```nginx
server {
    listen 443 ssl http2;
    server_name ada.example.com;
    # ssl_certificate and ssl_certificate_key: yours

    client_max_body_size 50m; # attachments

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    # the real-time stream: a long-lived response that must not be buffered
    location /.well-known/mercure {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_buffering off;
        proxy_read_timeout 24h;
    }
}
```

With Traefik on the same Docker network, two labels on the `php` service do it:
`traefik.http.routers.ada.rule=Host(`ada.example.com`)` and
`traefik.http.services.ada.loadbalancer.server.port=80`.

Whatever the proxy:

- It must pass the `Host` header and set `X-Forwarded-For` and `X-Forwarded-Proto`. Ada trusts them
  from private addresses (the host, the Docker network), which is where a proxy reaches it from;
  `TRUSTED_PROXIES` in `.env` narrows that to the addresses of yours.
- It must not buffer or cut `/.well-known/mercure`, the stream the answers arrive on.
- Port 8080 is plain HTTP and trusts those headers: keep it off the internet. Close it in the firewall,
  set `ADA_PORT=127.0.0.1:8080` when the proxy runs on the same host, or remove the `ports` block of
  `compose.prod.yaml` when the proxy shares the Docker network and reaches `php:80`.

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
