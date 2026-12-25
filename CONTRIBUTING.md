# Contributing

Contributions are welcome. By taking part you agree to the [Code of Conduct](CODE_OF_CONDUCT.md).
A security problem is not a regular issue: see [SECURITY.md](SECURITY.md).

## Development setup

You need Docker with the compose plugin, and `make`. The repository holds three projects: `api/`
(Symfony), `cli/` (the `ada` client) and `frontend/` (Vue single-page app).

```bash
git clone https://github.com/ada-assistant/ada.git && cd ada
make up                                 # build and start the stack
make api-install                        # composer install
make cli-install                        # composer install for the CLI
make api-migrate                        # apply the database migrations
docker compose exec -w /srv/app/api php php bin/console messenger:setup-transports
make api-fixtures                       # optional: demo data, administrator demo@example.com / password
```

Open **https://localhost** and accept the self-signed certificate. The `node` container installs the
frontend dependencies and runs the Vite dev server by itself. E-mails land in Mailpit
(`docker compose port mailer 8025` gives its address).

The fixtures store a starting configuration (a Mistral provider without its key, a model, a tier):
sign in as the demo account, open **Administration → Providers** and type your key, or replace the
provider with yours. Without the fixtures, create an administrator
(`bin/console ada:admin:create you@example.com --ask-password --no-email`) and add a provider,
a model and a tier there. Nothing is read from a file, and a change applies at once.

PHP commands run inside the `php` container: `make php` opens a shell there.

## Before a pull request

```bash
make ci      # quality gates, tests, frontend build and bundle budget for the three projects
make e2e     # the web interface in a browser (see below): not part of `make ci`, it has its own stack
```

`make help` lists the per-project targets (`api-quality`, `api-test`, `cli-test`, `front-test`, …).

A change to the messaging apps (`api/src/Channel/`) is also worth `make api-test-mattermost`: it starts a
throwaway Mattermost server (a 1.7 GB image, slow to boot on an ARM machine) and plays a whole exchange
against it, then removes it — linking an account, a private answer, a joined file, a mention in a channel. It is not part of
`make ci`.

### End-to-end tests

`e2e/` drives the whole application in a browser with [Playwright](https://playwright.dev): the journeys of the
web interface, a screenshot of every page in both themes on a desktop (Chromium) and on a phone (WebKit), and
accessibility checks. It runs on a stack of its own (`compose.e2e.yaml`): another database, no published
port, deterministic fixtures (`E2eFixtures`) and a scripted model provider (`e2e/llm-mock`), so it never touches
your development data and needs no API key.

```bash
make e2e-up          # once: build and start the stack (and after a change in api/ dependencies)
make e2e             # load the fixtures again and run everything
make e2e args="tests/chat.spec.ts --project=desktop"   # one file, one project
make e2e-build       # after a change in frontend/: the stack serves the built interface
make e2e-update      # a page changed on purpose: regenerate its reference screenshots, then read the diff
make e2e-down        # stop the stack and drop its volumes
```

The report of the last run is `e2e/playwright-report/index.html`; a failed test leaves its trace and a
screenshot in `e2e/test-results`. The reference screenshots are made on an ARM machine (the CI job runs on
one): on another architecture, trust the CI for them.

`make e2e-shot` is the quick way to look at a page without opening a browser. It writes a picture and the
accessibility tree of the page to `e2e/shots/`:

```bash
make e2e-shot path=/profile/security                         # the e2e stack, as user@example.com
make e2e-shot path=/admin/users user=admin project=mobile theme=dark
make e2e-shot path=/ click='role=button[name="Model and reasoning"]'   # after a click
make e2e-shot path=/scheduled-tasks stack=dev                # your development stack, as the demo account
```

It needs a Docker machine with about 3 GB of memory: a browser crashes on less.

- Add or update the tests that cover your change. A change to a page of the web interface comes with its
  journey in `e2e/tests`, and with its reference screenshots when it changes what the page looks like.
- A change to an entity ships with its migration: `make api-migration`, then read the result (a rename
  shows up as a drop and an add). Never edit a migration that shipped in a release.
- A change to an `/api/web` or `/api/cli` response needs `make api-openapi`.
- Branch off `main`, and describe in the pull request what changes and why, with any schema or
  configuration impact.

## Bugs and feature requests

Open an [issue](https://github.com/ada-assistant/ada/issues). For a bug, give the steps to reproduce,
what you expected, what happened and the relevant logs.
