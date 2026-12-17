# Contributing

Contributions are welcome. By taking part you agree to the [Code of Conduct](CODE_OF_CONDUCT.md).
A security problem is not a regular issue: see [SECURITY.md](SECURITY.md).

## Development setup

You need Docker with the compose plugin, and `make`. The repository holds three projects: `api/`
(Symfony), `cli/` (the `ada` client) and `frontend/` (Vue single-page app).

```bash
git clone https://github.com/ada-assistant/ada.git && cd ada
cp config.example.json config.json      # put your provider and API key in it
make up                                 # build and start the stack
make api-install                        # composer install
make cli-install                        # composer install for the CLI
make api-migrate                        # apply the database migrations
docker compose exec -w /srv/app/api php php bin/console messenger:setup-transports
make api-fixtures                       # optional: demo data, account demo@example.com / password
```

Open **https://localhost** and accept the self-signed certificate. The `node` container installs the
frontend dependencies and runs the Vite dev server by itself. E-mails land in Mailpit
(`docker compose port mailer 8025` gives its address).

PHP commands run inside the `php` container: `make php` opens a shell there. After editing
`config.json`, run `bin/console cache:clear` in it.

## Before a pull request

```bash
make ci      # quality gates, tests, frontend build and bundle budget for the three projects
```

`make help` lists the per-project targets (`api-quality`, `api-test`, `cli-test`, `front-test`, …).

A change to the messaging apps (`api/src/Channel/`) is also worth `make api-test-mattermost`: it starts a
throwaway Mattermost server (a 1.7 GB image, slow to boot on an ARM machine) and plays a whole exchange
against it, then removes it — linking an account, a private answer, a joined file, a mention in a channel. It is not part of
`make ci`.

- Add or update the tests that cover your change.
- A change to an entity ships with its migration: `make api-migration`, then read the result (a rename
  shows up as a drop and an add). Never edit a migration that shipped in a release.
- A change to an `/api/web` or `/api/cli` response needs `make api-openapi`.
- Branch off `main`, and describe in the pull request what changes and why, with any schema or
  configuration impact.

## Bugs and feature requests

Open an [issue](https://github.com/ada-assistant/ada/issues). For a bug, give the steps to reproduce,
what you expected, what happened and the relevant logs.
