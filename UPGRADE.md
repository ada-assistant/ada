# Upgrade

What to do, release by release, when an update asks for more than `docker compose pull && docker compose up -d`
(the generic procedure is in [Updating](docs/updating.md)). [Back up](docs/installation.md#backup) first, and read
the section of every version you skip, oldest first. A release without a section here needs nothing from you.

The changes themselves are in the [changelog](CHANGELOG.md).

## Upgrade to 0.7

From 0.6.x. Nothing to run, three things to know before the update:

- **Terminal conversations leave the web app.** Every conversation of the `ada` command line becomes invisible
  there. Its owner brings one back by reopening it in the terminal (`/resume`) and typing `/share`.
- **Terminal conversations older than 30 days are deleted** the night after the update, then every night. To keep
  them longer, set `advanced.device.conversation_retention_days` in **Administration → Advanced** right after the
  update. A terminal conversation whose machine was unlinked can no longer be reached and goes the same way.
- **Connectors are closed to the terminal.** Whoever used one from `ada` opens it again from the connector's page
  (**Terminal**).

An `ada` left running during the update no longer receives its answers: quit and start it again (`ada -c`).

## Upgrade to 0.6

From 0.5.x. **`config.json` is no longer read**: after the update the assistant answers nobody until the file is
imported (step 4, one command). Follow the steps in order. The database migrations run by themselves.

### 1. Back up (before the update)

`ada:backup:create` arrives with 0.6, so back up the way 0.5 did, from the directory of `compose.yaml`:

```bash
day=$(date +%F)

docker compose exec -T database pg_dump -U ada ada | gzip > "ada-db-$day.sql.gz"
docker compose exec -T php tar czf - -C /srv/app/media . > "ada-media-$day.tar.gz"
cp .env "ada-env-$day" && cp config.json "ada-config-$day.json" && cp compose.yaml "ada-compose-$day.yaml"
```

### 2. Get the compose file of 0.6

The simplest is to download it again and re-apply what you had changed in yours:

```bash
curl -fsSL https://github.com/ada-assistant/ada/releases/download/0.6.0/compose.yaml -o compose.yaml
```

**Check `ADA_VERSION` in `.env`**: the installation guide of 0.5 wrote it there, and it wins over the version of
the compose file. Set it to `0.6.0`, or remove the line.

If you would rather edit your own `compose.yaml`:

- `php`: the test of its `healthcheck` becomes `curl -fsS http://localhost/api/health/ready > /dev/null || exit 1`
  (it asked `localhost:2019/metrics`): the application now says whether it can serve.
- `worker-chat`, `worker-scheduler`, `worker-channels`, now checked by their heartbeat: replace
  `healthcheck: { disable: true }` with

  ```yaml
  healthcheck:
      test: ["CMD", "php", "bin/console", "ada:health:worker"]
      interval: 60s
      timeout: 30s
      retries: 3
      start_period: 60s
  ```

- In the `x-ada` block, add the rotation of the logs:

  ```yaml
  logging:
      driver: json-file
      options:
          max-size: 50m
          max-file: "5"
  ```

  or keep the logging driver you already have.
- In the `environment` of `x-ada`, add the variables 0.6 reads from `.env`; without them, what you write there is
  ignored:

  ```yaml
  ADA_LOG_LEVEL: ${ADA_LOG_LEVEL:-info}
  ADA_BACKUP_PASSPHRASE: ${ADA_BACKUP_PASSPHRASE:-}
  ADA_ENCRYPTION_KEY_PREVIOUS: ${ADA_ENCRYPTION_KEY_PREVIOUS:-}
  ```

- Add `- backups:/srv/app/backups` to the volumes of the `x-ada` block **and** of `php`, and `backups:` to the
  top-level `volumes`.
- Remove the two `config.json` lines under `volumes` (`- ${ADA_CONFIG_FILE:-./config.json}:/srv/app/config.json:ro`,
  in the `x-ada` block and in `php`).

### 3. Update

```bash
docker compose pull && docker compose up -d
```

### 4. Import `config.json` (required)

The providers, models, tiers, web search key, single sign-on, messaging apps and limits now live in the database,
encrypted, and are edited in the web interface by an administrator. Your `config.json` is imported once, as the
first configuration of the instance.

1. Import the file, from the directory that holds it (`-T` is what lets the command read it):

   ```bash
   docker compose exec -T php php bin/console ada:config:import < config.json
   ```

   Everything is kept under the names it had: conversations, scheduled tasks and linked SSO accounts refer to the
   tiers and the SSO providers by name. A file this version refuses is not imported: the command names the key,
   fix it in the file and run the command again. It only writes the first configuration, and refuses once the
   instance has one.
2. Check what the instance now runs on:

   ```bash
   docker compose exec php php bin/console ada:config:show
   ```

3. Make your account an administrator (it keeps its password), then sign in again with it: the configuration is
   edited in **Administration**, in the account menu, from now on.

   ```bash
   docker compose exec php php bin/console ada:admin:create you@example.com
   ```

4. **Delete `config.json`**, which holds your keys in clear, and remove `ADA_CONFIG_FILE` from `.env` if you had
   set it.

`ada:config:import` only exists in 0.6: coming from 0.5, update to 0.6 before any later version (you can also skip
the import and enter the configuration by hand in Administration, the [reference](docs/configuration/instance.md)
maps each page to its section).

From now on a change made in Administration applies from the next message: no `docker compose restart`.
The configuration is part of the backups, encrypted with `ADA_ENCRYPTION_KEY`: keep `.env` with them.

### 5. What else changes

- `ada:config:validate` is gone, `ada:config:show` replaces it.
- The `ada:user:*` commands are gone: accounts are created, edited, blocked and deleted on the Users page. Drop
  the scripts that called them.
- The production logs are JSON lines on stderr: `docker compose logs php worker-chat` shows them, and
  `var/log/prod.log` is no longer written (you can delete it). `ADA_LOG_LEVEL` in `.env` sets the lowest level
  kept (default `info`).

### 6. Back up with the new commands (recommended)

`ada:backup:create` writes to the `backups` volume. Bind it to a directory of the host that you copy elsewhere,
and read [Backup and restore](docs/backup.md).

### 7. Use the providers' own API (optional)

The import keeps every provider as an OpenAI-compatible one, which still works. For Anthropic, OpenAI, Gemini or
Mistral, open **Administration → Providers**, pick the type, empty the address, type the key again, save, then
**Test**. See [AI providers](docs/configuration/ai-providers.md).

### 8. Update the `ada` CLI

The client is released with the server: run `ada --update` on every machine that uses it.

## Upgrade to 0.5

From 0.4.0. Step 1 is required if your `config.json` has an `advanced.utility` key, the others are optional. The
database migrations run by themselves.

### 1. Replace `advanced.utility` (before the update)

`advanced.utility` is removed, and the `php` container refuses to start while `config.json` still carries it. Titles
now run on the model of their conversation; only the memory keeps a model of its own. In `config.json`, move the model
to `advanced.memory.model` (merge it with an existing `memory` object; if `advanced.memory.model` is already set,
just delete `utility`):

```json
"advanced": {
    "memory": { "model": "qwen4b" }
}
```

Then `docker compose pull && docker compose up -d`. To check a configuration without restarting, use
`docker compose exec php php bin/console ada:config:validate`. If you pinned the chat and the internal calls to
different llama.cpp slots, titles now use the `options` of the conversation's model (see
[AI providers](docs/configuration/ai-providers.md#a-small-model-you-host-yourself)).

### 2. Keep the public host in the reverse proxy

The isolated frame of an artifact loads its charting and diagram scripts from the origin Ada sees. A proxy that
rewrites `Host` leaves HTML artifacts without charts and diagrams blank. See
[Reverse proxy](docs/installation.md#reverse-proxy).

### 3. Mind the storage space (optional)

Generated files count towards 500 MB per user (`advanced.artifacts.max_storage_mb`). An account already above it
creates nothing more until something is deleted from the library: raise the limit if that is too tight.

### 4. Reinstall the app on iOS (optional)

Remove the app from the home screen and add it again for the splash screen to appear.

### 5. Update the `ada` CLI

The client is released with the server: run `ada --update` on every machine that uses it.

## Upgrade to 0.3

From 0.2.0. Step 1 is required, the others are optional: the last two are for answering in a messaging app and
for a small model you host yourself, whose time to answer is mostly the time it takes to read the prompt. A model
that carries none of the new keys behaves as before, and messaging apps stay off until `config.json` has a
`channels` section.

### 1. Hand the volumes and `config.json` over to the unprivileged user (required)

The image now runs as `www-data` (uid and gid 82). The files an older release wrote in the volumes belong to
root, and a `config.json` in mode 600 cannot be read any more. From the directory of `compose.yaml`, with the
`ADA_VERSION=0.3.0` set in `.env`:

```bash
docker compose pull
docker compose down
docker compose run --rm --no-deps --user root --cap-add CHOWN --entrypoint chown php \
    -R www-data:www-data /srv/app/api/var /srv/app/media
sudo chgrp 82 config.json && chmod 640 config.json
docker compose up -d
```

### 2. Harden the compose file (recommended)

Take three settings from the `compose.yaml` of this release:

- in the `x-ada` block, next to `restart`:

  ```yaml
      security_opt:
          - no-new-privileges:true
      cap_drop:
          - ALL
  ```

- in the `php` service, the one capability its binary declares:

  ```yaml
          cap_add:
              - NET_BIND_SERVICE
  ```

- the port is now published on `127.0.0.1` by default (`"${ADA_PORT:-127.0.0.1:8080}:80"`). Nothing changes for
  a reverse proxy on the same host. If yours reaches Ada from another host, set `ADA_PORT=8080` in `.env` and
  keep the port closed to everything else in the firewall.

### 3. Add the `worker-channels` service (only to use a messaging app)

The compose file gained a service. Take it from the `compose.yaml` of this release, next to `worker-chat`:

```yaml
    worker-channels:
        <<: *ada
        healthcheck:
            disable: true
        depends_on:
            php:
                condition: service_healthy
        command: php bin/console ada:channels:run
```

Then follow [Messaging apps](docs/configuration/messaging-apps.md).

### 4. Give a self-hosted model the `small` profile (optional)

1. In `config.json`, add `"profile": "small"` to the model. It sends every tool from the first request (so the
   server's prompt cache survives a skill being read), keeps the user's memory out of the prompt, uses a shorter
   system prompt, and no longer offers file creation, notification or news tools. A key you write on the model
   overrides the preset: `inline_memory` and `compact_prompt` keep your value, and `exclude_tools` **replaces** the
   profile's list (`[]` offers every tool). The [reference](docs/configuration/instance.md) lists the keys.

   ```json
   "home": { "platform": "local", "model": "qwen3-35b-a3b", "privacy": "private", "profile": "small" }
   ```

2. Apply the configuration, then warm the model's cache so the first message does not pay for the whole prompt:

   ```bash
   docker compose exec php php bin/console cache:clear
   docker compose exec php php bin/console ada:ai:warmup --tier=<tier>
   ```

3. With llama.cpp, start the server with `-b 1024` (the default 2048 saves its cache too rarely for a short prompt,
   see [AI providers](docs/configuration/ai-providers.md#a-small-model-you-host-yourself)). Restarting the server
   empties its cache: run the warm-up again.

### 5. Update the `ada` CLI

The client is released with the server: run `ada --update` on every machine that uses it.

## Upgrade to 0.2

From 0.1.0. Steps 1 and 2 are required, the others are optional.

### 1. TLS moves to a reverse proxy

The stack of 0.1.0 obtained its own certificate and listened on ports 80 and 443. It now serves plain HTTP
on `ADA_PORT` (8080 by default) and leaves TLS to a reverse proxy.

1. Download the new compose file as `compose.yaml` and delete the old `compose.prod.yaml`: the commands of
   the documentation no longer carry `-f`. `.env` and `config.json` are unchanged.

   ```bash
   curl -fsSL https://raw.githubusercontent.com/ada-assistant/ada/0.2.0/compose.prod.yaml -o compose.yaml
   rm compose.prod.yaml
   ```

2. Put a [reverse proxy](docs/installation.md#reverse-proxy) in front of port 8080 for `ADA_DOMAIN`.
3. Set `ADA_VERSION=0.2.0` in `.env`, then `docker compose pull && docker compose up -d`.
4. Remove the two certificate volumes the stack no longer uses (the prefix is your directory name):

   ```bash
   docker volume rm ada_caddy_data ada_caddy_config
   ```

Sessions, passkeys and data are kept: the host name does not change. Two optional variables appear:
`ADA_PORT` (`127.0.0.1:8080` keeps the port off the network) and `TRUSTED_PROXIES` (`private_ranges`, which
covers a proxy on the host or the Docker network).

### 2. Update while no conversation is running

The queue is now signed with `APP_SECRET`, and a worker refuses a job it cannot verify. A message sent with
0.1.0 and still unanswered when the new workers start is refused: update while nothing is running, or send
that message again afterwards.

### 3. Tidy the memory of existing accounts (optional)

The migrations run by themselves. New facts are filed and deduplicated from now on; the memory an account
built under 0.1.0 can be brought up to the same level once. Each command calls the model, so start with one
account (`--owner=<email>`, or leave it out for every account).

```bash
# see what would be merged, nothing is written
docker compose exec php php bin/console ada:memory:maintenance --owner=<email> --dedupe --dry-run
# merge it: what is removed goes to the archive, restorable from the theme's "recent merges"
docker compose exec php php bin/console ada:memory:maintenance --owner=<email> --dedupe
# write the note of every theme now rather than over the nightly passes
docker compose exec php php bin/console ada:memory:maintenance --owner=<email> --resummarize
```

`ada:memory:audit --owner=<email>` reports the duplicates without changing anything.

New optional keys under `advanced.memory` in `config.json` (see the
[reference](docs/configuration/instance.md)): `model` (a model of its own for the memory, the utility model
by default), `archive_days`, `synthesis_chars` and `dream`. The weekly reflection `dream` is off: judge it on a
real account before enabling it.

```bash
docker compose exec php php bin/console ada:memory:dream --owner=<email> --dry-run
```

After editing `config.json`, run `ada:config:validate` then `docker compose restart`.

### 4. Readable errors from the web interface (optional)

The web interface now reports its errors to your `SENTRY_DSN`, through Ada. To get readable stack traces,
upload the `ada-sourcemaps.tar.gz` of the release once: see
[Environment variables](docs/configuration/environment.md#readable-stack-traces-for-the-web-interface).
Nothing changes without a DSN.

### 5. Update the `ada` CLI

The client is released with the server: run `ada --update` on every machine that uses it.
