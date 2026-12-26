# Ada documentation

- [Installation](installation.md): host Ada with Docker Compose, back it up.
- [Updating](updating.md): move to a new release; [UPGRADE.md](../UPGRADE.md) lists what a version asks of you.
- [Configuration](configuration/README.md): what is configured where.
  - [Instance configuration](configuration/instance.md): providers, models, agent tiers, web search, single sign-on, tuning, set in Administration.
  - [Messaging apps](configuration/messaging-apps.md): answer in Mattermost, Telegram or Slack.
  - [AI providers and agent tiers](configuration/ai-providers.md): connect a provider, pick the models.
  - [Environment variables](configuration/environment.md): the `.env` next to the compose file.
- [Administration](administration.md): administrators, accounts, quotas, usage and costs, security alerts, audit journal.
- [Backup and restore](backup.md): archive the database and the files, schedule it, restore on a new server.
- [Operations](operations.md): health checks, `ada:status`, logs, failed messages.
- [Ada CLI](cli.md): install the `ada` command-line client and connect a machine.

To work on Ada itself, see [CONTRIBUTING.md](../CONTRIBUTING.md).
