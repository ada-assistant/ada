# Updating

An update is a newer image: the database migrations are applied when it starts.

Read the [release notes](https://github.com/ada-assistant/ada/releases) of every version you skip, and
[back up](installation.md#backup) first.

```bash
# set ADA_VERSION in .env to the release you want, then
docker compose pull
docker compose up -d
```

The `php` service applies the migrations before it serves anything; the workers wait for it. Going
back to an older release after its migrations ran is not supported: restore the backup instead.

## After an update

- Check `config.json` against the new version: `ada:config:validate` reports a key it no longer accepts.

  ```bash
  docker compose exec php php bin/console ada:config:validate
  ```

- Update the `ada` CLI on the machines that use it: it is released with the server under the same tag
  (`ada --update`, see [the CLI guide](cli.md#updating)).
- An open browser tab offers the new interface with an "Update" prompt.

## From 0.1.0

The stack of 0.1.0 obtained its own TLS certificate and listened on ports 80 and 443. It now serves
plain HTTP on `ADA_PORT` (8080) and leaves TLS to a reverse proxy:

1. Download the new compose file as `compose.yaml` and delete the old `compose.prod.yaml`: the
   commands of this documentation no longer carry `-f`. `.env` and `config.json` are unchanged.

   ```bash
   curl -fsSL https://raw.githubusercontent.com/ada-assistant/ada/<version>/compose.prod.yaml -o compose.yaml
   rm compose.prod.yaml
   ```

2. Put a [reverse proxy](installation.md#reverse-proxy) in front of port 8080 for `ADA_DOMAIN`.
3. `docker compose up -d`, then remove the two certificate volumes it no longer uses:
   `docker volume rm ada_caddy_data ada_caddy_config` (the prefix is your directory name).

Sessions, passkeys and data are kept: the host name does not change.

The jobs waiting in the queue are now signed, and a worker refuses one it cannot verify. A message
sent with 0.1.0 and still unanswered when you update is refused by the new workers: update while no
conversation is running, or send that message again afterwards.
