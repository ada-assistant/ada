# Updating

An update is a newer image: the database migrations are applied when it starts.

Read the [release notes](https://github.com/ada-assistant/ada/releases) and the
[upgrade notes](#upgrade-notes) of every version you skip, and [back up](backup.md) first (`ada:backup:create`).

```bash
# set ADA_VERSION in .env to the release you want (or download the compose.yaml
# of that release again, see the installation guide), then
docker compose pull
docker compose up -d
```

An `ADA_VERSION` set in `.env` wins over the version of the compose file: after downloading the new one, change
that line or remove it.

The `php` service applies the migrations before it serves anything; the workers wait for it. Going
back to an older release after its migrations ran is not supported: [restore the backup](backup.md#restore-on-a-new-server) instead.

## After an update

- A release can add a service to `compose.yaml`: download the compose file of the release rather than keeping
  yours. `worker-cli`, which runs the turns of the terminals on a queue of their own, is one of them; a compose
  file that predates it keeps working, with those turns going through `worker-chat`.
- Check the configuration against the new version: `ada:config:show` fails with the key a release no
  longer accepts, which is then fixed in Administration.

  ```bash
  docker compose exec php php bin/console ada:config:show
  ```

- Update the `ada` CLI on the machines that use it: it is released with the server under the same tag
  (`ada --update`, see [the CLI guide](cli.md#updating)).
- An open browser tab offers the new interface with an "Update" prompt.

## Upgrade notes

A release that asks for more than the commands above has a section in [UPGRADE.md](../UPGRADE.md): read
the one of every version you skip, oldest first.
