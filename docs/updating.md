# Updating

An update is a newer image: the database migrations are applied when it starts.

Read the [release notes](https://github.com/ada-assistant/ada/releases) of every version you skip, and
[back up](installation.md#backup) first.

```bash
cd /srv/ada
# set ADA_VERSION in .env to the release you want, then
docker compose -f compose.prod.yaml pull
docker compose -f compose.prod.yaml up -d
```

The `php` service applies the migrations before it serves anything; the workers wait for it. Going
back to an older release after its migrations ran is not supported: restore the backup instead.

## After an update

- Check `config.json` against the new version: `ada:config:validate` reports a key it no longer accepts.

  ```bash
  docker compose -f compose.prod.yaml exec php php bin/console ada:config:validate
  ```

- Update the `ada` CLI on the machines that use it: it is released with the server under the same tag
  (`ada --update`, see [the CLI guide](cli.md#updating)).
- An open browser tab offers the new interface with an "Update" prompt.
