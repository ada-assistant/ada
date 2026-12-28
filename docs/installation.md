# Installation

Ada runs with Docker Compose: one published image for the web server and the three workers, and
PostgreSQL for the data and the message queue, all described by one compose file.

## Requirements

- A server with Docker and the compose plugin.
- A reverse proxy that terminates TLS for your host name (Caddy, nginx, Traefik, …): Ada serves
  plain HTTP and leaves the certificates to it. See [Reverse proxy](#reverse-proxy).
- A model to talk to: an API key for Anthropic, OpenAI, Google Gemini, Mistral or any OpenAI-compatible provider,
  or a server you host (Ollama, llama.cpp, vLLM).

## Get the files

In the directory you want Ada to live in, download the compose file and write a `.env` next to it:

```bash
curl -fsSL https://github.com/ada-assistant/ada/releases/latest/download/compose.yaml -o compose.yaml
cat > .env <<EOF
ADA_DOMAIN=ada.example.com
APP_LOCALE=en
APP_SECRET=$(openssl rand -hex 32)
ADA_ENCRYPTION_KEY=$(openssl rand -hex 32)
MERCURE_JWT_SECRET=$(openssl rand -hex 32)
DB_PASSWORD=$(openssl rand -hex 24)
APP_URL_FROM=ada@example.com
MAILER_DSN=null://null
VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=
EOF
chmod 600 .env
```

Nothing else of the repository is needed: the image (`ghcr.io/ada-assistant/ada`) carries the
application and the built web interface.

The three secrets are generated as the file is written. The rest is yours to set:

| Variable | Value |
|---|---|
| `ADA_DOMAIN` | Your public host name, without scheme. Passkeys are bound to it: changing it later invalidates every registered passkey. |
| `APP_LOCALE` | The default language of the interface: `en` or `fr`. |
| `APP_URL_FROM`, `MAILER_DSN` | The sender address and the [mailer](https://symfony.com/doc/current/mailer.html) that delivers password resets and task results, e.g. `smtp://user:pass@smtp.example.com:587`. `null://null` sends nothing. |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` | The key pair of web push notifications. Empty, notifications stay in the interface and e-mail. |

The image generates the web push key pair; paste the two lines it prints into `.env`:

```bash
docker compose run --rm --no-deps php php bin/console ada:generate-vapid-keys
```

Keep `.env` with your backups: `ADA_ENCRYPTION_KEY` is the key that encrypts the secrets Ada stores
(the keys of your AI providers, calendar addresses, connector tokens), and a database restored without it cannot be read. It can be
[rotated](administration.md#rotate-the-encryption-key). Ada
listens on port 8080 of the host itself (`127.0.0.1`); `ADA_PORT` changes it, and the
[environment reference](configuration/environment.md) lists the other optional variables.

## Start

```bash
docker compose up -d
docker compose logs php        # ends with the address that creates the first administrator
```

The `php` service applies the database migrations before it serves anything, and the three workers start
once it is healthy: the first start takes a minute or two. Ada now answers in plain HTTP on port 8080:
point your reverse proxy at it, then open the address the logs gave (`https://<ADA_DOMAIN>/setup#token=…`) and create
your account. It is valid for 24 hours and only while the instance has no account at all; restarting `php` prints a new one.
Do it right away: whoever reads the logs of the container can use it. From the console, for a scripted installation:

```bash
docker compose exec php php bin/console ada:admin:create you@example.com --first=Your --last=Name --ask-password --no-email
```

This first account is an [administrator](administration.md#administrators): the one who sets the
instance up and manages the others, from the web interface.

## Configure the assistant

Until it has a model, the chat says the assistant is not configured yet. In the account menu, open
**Administration** and add, in this order:

1. **Providers**: a name (`mistral`), the type (Mistral) and your key. For any other OpenAI-compatible server,
   leave the type generic and give the address of the API, which is the host root, **without** `/v1`. Save, then
   **Test**: the provider is asked for its models with the key you typed.
2. **Models**: a name (`small`), the provider, and the model as the provider names it
   (`mistral-small-latest`).
3. **Model picker**: a name (`fast`), a label people will read (`Fast`) and the model.

Send a message: it is answered at once, nothing has to be restarted. Web search, single sign-on,
messaging apps and the limits are on the other pages; each is described in the
[configuration reference](configuration/instance.md).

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
- It must keep the public host and port in `Host`: the isolated frame of an artifact only loads
  its charting and diagram scripts from the origin Ada sees. With a rewritten host, HTML artifacts
  lose their charts and diagrams stay blank.
- If it sets a `Permissions-Policy` header of its own, that header must allow `microphone=(self)`:
  Ada sends it for [dictation](configuration/instance.md#dictation-and-reading-aloud), and a proxy
  that answers `microphone=()` takes the microphone away from the message box.
- Port 8080 is plain HTTP and trusts those headers: keep it off the internet. It is published on
  `127.0.0.1` only, which is what a proxy on the same host needs. For a proxy on another host, set
  `ADA_PORT=8080` and close the port in the firewall to everything but the proxy (a port published by
  Docker is not filtered by `ufw`); remove the `ports` block of `compose.yaml` when the proxy shares
  the Docker network and reaches `php:80`.

## Day to day

```bash
docker compose logs -f php worker-chat      # follow the logs
docker compose exec php php bin/console ada:config:show
```

`ada:config:show` prints what the instance is configured with, secrets left out. `ada:status` says
whether everything runs; see [Operations](operations.md) for it, the health endpoints and the logs.

## Backup

Three things make an installation: the database (your configuration is in it), the `media` volume (uploads and
generated files) and `.env` (it holds the encryption key). Ada backs up the first two itself:

```bash
docker compose exec php php bin/console ada:backup:create
```

[Backup and restore](backup.md) says what the archive holds, how to encrypt and schedule it, and how to restore it on a
new server. Keep `.env` apart from the archives.

## Next

- [Configure](configuration/README.md) more models and tiers, web search and single sign-on.
- [Create accounts and set quotas](administration.md).
- [Connect a machine](cli.md) with the `ada` command-line client.
- [Update](updating.md) when a new release ships.
