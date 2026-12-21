# Configuration

An instance is configured in two places:

| Where | Holds | Reference |
|---|---|---|
| **Administration**, in the web interface | The AI providers and their keys, the models, the agent tiers, web search, single sign-on, messaging apps, tuning. | [Instance configuration](instance.md), [AI providers and agent tiers](ai-providers.md), [Messaging apps](messaging-apps.md) |
| `.env`, next to `compose.yaml` | The deployment: version, host name, secrets, database passwords, mailer, web push. | [Environment variables](environment.md) |

What belongs to one person (calendars, feeds, MCP connectors, notifications, memory) is set by that
person in the web interface. Accounts and quotas are managed by an
[administrator](../administration.md).

## Applying a change

| After editing | |
|---|---|
| A page of Administration | Nothing: it applies from the next message. |
| `.env` | `docker compose up -d` |

A page is checked as it is saved: what Ada cannot run on is refused with the reason, and the
configuration in use stays as it was. `ada:config:show` prints it from the console:

```bash
docker compose exec php php bin/console ada:config:show
```

## Secrets

`.env` holds its secrets in clear: keep it readable by you only (`chmod 600`). What is typed in
Administration (provider keys, client secrets, bot tokens) and the secrets Ada stores for its users
(calendar addresses, connector tokens) are encrypted in the database with a key derived from
`APP_SECRET`, or with `ADA_ENCRYPTION_KEY` when you set one. They are never shown again once saved.
