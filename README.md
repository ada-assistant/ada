# Ada

[![CI](https://github.com/ada-assistant/ada/actions/workflows/ci.yml/badge.svg)](https://github.com/ada-assistant/ada/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Ada is a self-hostable, configurable AI agent** — with tools, memory, skills and real-time chat — built on
Symfony.

Point it at the LLM provider of your choice (Anthropic, OpenAI, Google Gemini, Mistral, or any
OpenAI-compatible server — Scaleway, OVHcloud, a local Ollama, …), give it the tools you need, and extend it
with MCP connectors.

---

## Features

- **Bring your own model** — Anthropic, OpenAI, Google Gemini and Mistral through their own API, and any
  OpenAI-compatible server (Scaleway, OVHcloud, a local Ollama, …), selected per *tier*: configure as many
  tiers as you want, name them and describe them freely, and pick which one is the default.
- **Real-time streaming chat** — a single response bubble that morphs from "thinking" to
  "Using {tool}…" to streamed text, over Mercure (SSE).
- **Tools & skills** — the assistant calls tools (web search, weather, news, calendars, RSS,
  scheduling, …) guided by on-demand *skills* (progressive disclosure).
- **Memory** — a rolling working-memory summary plus long-term facts filed in themes, each with a
  privacy level that decides which model may read it.
- **MCP connectors** — plug any MCP server in from the web interface, with a permission per tool.
- **Terminal client** — the `ada` CLI is a sandboxed agent working in your project directory, with approvals and `/undo`.
- **Attachments and generated files** — send images, PDFs and Office documents; get PDF, Word and Excel files back.
- **Artifacts and library** — documents, slide decks, interactive pages and diagrams that open beside the conversation, stay editable by you and by Ada, keep their versions and live in your library.
- **Sign-in** — password, passkeys, TOTP, and any OpenID Connect provider (Authelia, Keycloak, …).
- **Human-in-the-loop** — sensitive actions (scheduling…) require explicit
  approval.
- **Scheduling & notifications** — scheduled tasks started by the clock (hourly to monthly, any time zone), a
  feed, a calendar or a webhook, drafted from a sentence, able to stay silent until there is news and to
  remember from one run to the next, with web-push notifications.
- **Administration** — providers, models, tiers, accounts and quotas are set in the web interface, with
  usage and estimated costs, an audit journal, status and diagnostics pages.
- **Several accounts** — each with its own conversations, memory, calendars and feeds, and monthly token quotas.
- **Backup and restore** — one command archives the database and the files, on a schedule if you like.
- **Secrets encrypted at rest** — calendar URLs, connector secrets and device tokens are encrypted in the database.

## Tech stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.6, Symfony 8.2 |
| Database | PostgreSQL 18 (dev/prod, also the message queue) — SQLite for the test suite |
| Frontend | Vue 3 single-page app (Vite, TypeScript, Pinia, Tailwind CSS) over a JSON API |
| AI | `symfony/ai-bundle` — Anthropic, OpenAI, Gemini, Mistral and generic OpenAI-compatible bridges |
| Messaging | Symfony Messenger + Mercure (SSE) |
| Server | FrankenPHP (Caddy + PHP + built-in Mercure hub) |

## Quick start

On a server with Docker, behind your reverse proxy:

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
docker compose up -d
docker compose logs php   # ends with the address that creates the first administrator
```

Open that address, create your account, sign in, open **Administration** in the account menu and add your model provider, a model and a tier: the assistant
answers from the next message.

Ada serves plain HTTP on port 8080 of the host (`127.0.0.1`): point the proxy that terminates TLS for your host name at it.
The [installation guide](docs/installation.md) explains each step and shows the proxy configuration.

## Documentation

- **[Installation](docs/installation.md)**, **[updating](docs/updating.md)** (with the [upgrade notes](UPGRADE.md)),
  **[backup and restore](docs/backup.md)** and **[operations](docs/operations.md)**.
- **[Configuration](docs/configuration/README.md)**: [the instance](docs/configuration/instance.md),
  [AI providers and tiers](docs/configuration/ai-providers.md),
  [messaging apps](docs/configuration/messaging-apps.md),
  [environment variables](docs/configuration/environment.md).
- **[Administration](docs/administration.md)**: administrators, accounts, quotas, usage and costs, audit journal.
- **[Ada CLI](docs/cli.md)**: connect a machine with the `ada` command-line client.

## Contributing

Contributions are welcome: [CONTRIBUTING.md](CONTRIBUTING.md) covers the development setup and what a
pull request needs.

## License

Ada is open-source software released under the [MIT License](LICENSE).
