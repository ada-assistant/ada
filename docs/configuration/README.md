# Configuration

Two files sit next to `compose.prod.yaml`:

| File | Holds | Reference |
|---|---|---|
| `config.json` | The AI providers and their keys, the models, the agent tiers, web search, single sign-on, tuning. | [`config.json`](config-json.md), [AI providers and agent tiers](ai-providers.md) |
| `.env` | The deployment: version, host name, secrets, database passwords, mailer, web push. | [Environment variables](environment.md) |

What belongs to one person (calendars, feeds, MCP connectors, notifications, memory) is set by that
person in the web interface. Accounts and quotas are managed from the
[console](../administration.md).

## Applying a change

| After editing | Run |
|---|---|
| `config.json` | `docker compose -f compose.prod.yaml restart` |
| `.env` | `docker compose -f compose.prod.yaml up -d` |

Check `config.json` first: a file Ada cannot read stops the `php` service from starting.

```bash
docker compose -f compose.prod.yaml exec php php bin/console ada:config:validate
```

`ADA_CONFIG_FILE` in `.env` mounts a `config.json` kept somewhere else.

## Secrets

`config.json` and `.env` hold API keys and secrets in clear: keep them readable by you only
(`chmod 600`). The secrets Ada stores in its database (calendar addresses, connector tokens) are
encrypted with a key derived from `APP_SECRET`, or from `ADA_ENCRYPTION_KEY` when you set one.
