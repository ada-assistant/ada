# Changelog

All notable changes to Ada are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html): before 1.0, a minor version may break
compatibility, and the notes of each release say how to move to it.

The server, the web interface and the `ada` command-line client are released together under one tag.

## [Unreleased]

### Added

- **Dictation**: with a transcription model (a model whose `modalities.input` is `["audio"]`, a local Whisper included), the message box gets a microphone. The recording is transcribed by that model only, never stored, and the text is put in the message for you to read before sending.
- **Read aloud**: with an audio model declared as a voice (`advanced.voice.read_aloud`), an answer can be listened to. See [Dictation and reading aloud](docs/configuration/instance.md#dictation-and-reading-aloud). A reverse proxy that sets its own `Permissions-Policy` must allow `microphone=(self)`.

### Changed

- **The terminal is closed off from the web app by default.** A conversation of the `ada` command line is no longer listed, readable or followed live in the web app until `/share` is typed in it (`/unshare` takes it back); the conversations that exist become hidden. The connectors of an account are no longer offered to a terminal until one is opened to it from its page. An approval a terminal waits for, and stopping its turn, are decided in the terminal only. See [What the web app sees](docs/cli.md#what-the-web-app-sees) and the [upgrade notes](UPGRADE.md).
- A terminal conversation is deleted 30 days after its last activity (`advanced.device.conversation_retention_days`).

### Fixed

- The web app no longer shows a tool call as approved when the server refused to record the decision.
- A connector tool that takes no argument no longer makes Mistral refuse every message of the conversation that uses it, and the scheduled-tasks skill no longer does either.
- **Retry** and **Try another model** stay under an assistant error for as long as it answers the last message, also after the page is reloaded or a retry fails again.
- The **Memories** page shows a theme's note being rewritten as soon as a fact is changed, then the new note without a reload.
- A fact made private while a theme's note is being written can no longer stay in what models that read only public facts are given.

## [0.6.0] - 2026-12-26

### Added

- Anthropic, OpenAI, Google Gemini and Mistral are served through their own API: give a provider its `type` and its key. It brings Anthropic's prompt cache and signed thinking, OpenAI's Responses API (which Ada tells to store nothing) and Gemini's native API, and the Models page suggests the models each is known to serve. Any other OpenAI-compatible server works as before. See [AI providers](docs/configuration/ai-providers.md).
- A script or a program Ada writes is now a **code** artifact: it opens in the panel beside the conversation with syntax highlighting, can be edited by hand, keeps its versions and downloads under its file name.
- The first administrator can be created from the browser: while the instance has no account, the `php` service prints a one-time address at start. `ada:admin:create` still works. See [Installation](docs/installation.md#start).
- **Administration → Diagnostics** lists what is silently missing (e-mail, push, encryption key, web search, error reporting) and tries an e-mail, a push notification or a model on demand. See [Operations](docs/operations.md).
- **Administration → Status** shows the checks, the workers, the queues and the recurring jobs, and lists the failed messages without their content: maintenance and e-mails can be sent again, anything can be deleted. Failed messages are now deleted after 30 days, and a chat turn that ends up there leaves an error line in its conversation. See [Operations](docs/operations.md).
- The encryption key of the stored secrets can be rotated: `ADA_ENCRYPTION_KEY_PREVIOUS` keeps the former keys readable, `ada:secrets:rotate` re-encrypts every value with the current one and `ada:secrets:status` shows which key each is written with. See [Administration](docs/administration.md#rotate-the-encryption-key).
- `ada:status` shows whether the instance is healthy: the checks, the workers, the queues, the failed messages by class and the recurring jobs.
- Every worker and messaging listener writes a heartbeat, and three public endpoints (`/api/health/live`, `/api/health/ready`, `/api/health`) answer for a monitor. See [Operations](docs/operations.md).
- `ADA_LOG_LEVEL` sets the level of the production logs.
- `ada:backup:create`, `ada:backup:list`, `ada:backup:verify` and `ada:backup:restore`: one archive of the database and the media files, optionally encrypted by `ADA_BACKUP_PASSPHRASE`, restorable on a new installation. `advanced.backup` in the configuration schedules it and sets how many archives are kept. See [Backup and restore](docs/backup.md).
- The image carries the PostgreSQL 18 client, and `compose.yaml` a `backups` volume. A new CI job restores a backup on a machine that starts from nothing.
- An administrator role and an **Administration** space in the web interface. Its Users page lists the accounts with their usage, creates them, edits their name, address, role and quotas, blocks them, removes a lost authenticator app and deletes them. `ada:admin:create` creates the first administrator from the console, or makes an existing account one; the last one can never be removed, blocked or deleted. See [Administration](docs/administration.md).
- The instance is configured in Administration: providers, models, tiers, web search, single sign-on, messaging apps and limits each have a page, with a **Test** button on a provider. See [Instance configuration](docs/configuration/instance.md).
- `ada:config:show` prints what the instance is configured with, without any secret.
- The chat says so when no model is configured yet, instead of failing.
- Security alerts: the owner of an account is told, in their inbox and by e-mail, when their password or e-mail address changes, when a terminal is linked and when an administrator removes their authenticator app. See [Security alerts](docs/administration.md#security-alerts).
- An audit journal: sign-ins, changes to how an account is reached, terminals, connectors, approved tool calls and administration are recorded, read and exported in **Administration → Audit**. Each account sees its own under **Profile → Security**. Kept one year by default (`advanced.audit`). See [Audit journal](docs/administration.md#audit-journal).
- A usage history: who consumed what, on which model and from where, with a cost estimated from a price written on each model. **Administration → Usage** groups and exports it, and each account reads its previous months under **Profile → Usage**. Kept 24 months by default (`advanced.usage`). See [Usage and costs](docs/administration.md#usage-and-costs).
- A warning, once a month, when an account passes 80% of its monthly quota.
- The quota a new account starts with is a setting (`advanced.quota`).
- An account is told, in its inbox and by e-mail, when it signs in from a browser it has never used.
- The thinking of a model is listed among the steps of an answer, with its duration; its text is still never shown.
- In the app installed on an iPhone or iPad, a notification that iOS brought back without opening is offered when you return.

### Changed

- **Breaking: `config.json` is no longer read.** The configuration lives in the database, encrypted with the key of the stored secrets, so the keys of the providers, the SSO client secrets and the bot tokens are no longer in clear on disk. `ada:config:import` imports the file once, as the first configuration; this command only exists in 0.6. See [Upgrade to 0.6](UPGRADE.md#upgrade-to-06).
- With Sentry enabled, the SDK is now version 6: an exception that is logged and then thrown makes one event instead of two, and the `code` and `state` query parameters are filtered out.
- A change of configuration applies from the next message, without `docker compose restart`: the workers restart by themselves after their current message.
- The configuration is part of the backups, and of the rotation of the encryption key.
- The installation instructions download `compose.yaml` from the latest release, where it is already pinned to that release: no version number to write by hand.
- The healthcheck of the `php` service asks the application, not only the web server, and the three workers have a healthcheck of their own. The compose file of an installation has to be updated: see [UPGRADE.md](UPGRADE.md).
- In production the logs are JSON lines on stderr (`docker compose logs`), not `var/log/prod.log`.
- The start of a request stays identical from one turn to the next, and during a turn, so that the prompt cache of a provider serves more of it. A conversation keeps the memory it first read until a fact is edited.
- The steps of an answer open in a panel (a sheet on a phone) instead of unfolding in the conversation.
- The web interface is tidier on a desktop and on a phone: listing headers, empty states, rows that wrap instead of being cut, and a composer docked at the bottom of a new conversation on a phone.

### Removed

- `config.json`, `config.example.json` (no longer published with a release), the `ADA_CONFIG_FILE` variable and the `ada:config:validate` command.
- The `ada:user:*` commands (`create`, `edit`, `delete`, `list`, `reset-quota`): accounts are managed in Administration. `ada:admin:create` is what is left of them.

### Fixed

- Ada no longer fails to start when the id of its encryption key is made of digits only, which happens to about 2% of keys.
- In the app installed on an iPhone or iPad, a download no longer leaves Ada for a system page with no way back: the file is handed to the share sheet.
- The administration guide gave 1,000,000 tokens each as the default monthly quota; it is 5,000,000 in and 1,000,000 out.
- The address of a feed is encrypted in the database, like those of calendars and connectors. The migration encrypts the existing ones.
- In the app installed on an iPhone or iPad, a push notification moves the badge of the icon while the app is closed, and the area behind the status bar follows a change of theme.
- A fact of the memory is no longer dropped as a duplicate when its theme is created in the same maintenance pass.
- With the `ada` CLI, `/undo` restores the files of a permanent batch deletion.
- A change of a scheduled task refused by Ada (an invalid time zone or recurrence) is no longer saved in part.

### Security

- A percent-encoded path (`/api/%77eb/…`) no longer walks around the same-origin check of the web API, nor around the recent sign-in a new passkey asks for.
- A blocked account no longer runs anything: its scheduled, feed, calendar and webhook tasks stop (a webhook URL answers 404) and no push, e-mail or messaging notification leaves for it.
- An SSO identity is bound to the issuer it was made under. After the `issuer` of a provider changes, the accounts linked to it sign in another way and link the provider again from their profile.
- For 24 hours after an administrator changed the address of an account, no password reset link is sent to it: the owner, told at the previous address, has that long to react.
- With Sentry enabled, the addresses of outbound requests (feeds, calendars, connectors) no longer travel as breadcrumbs of an error.
- The dependencies with a published advisory are updated.
- The production logs no longer carry the query string of a request (search text, the address of a feed, the codes of a single sign-on).

## [0.5.1] - 2026-12-21

### Changed

- The details of a tool approval request are folded, and "always allow" is a button.
- The "Ada" signature above answers is gone, and the duration of a turn moves into the summary of its steps.

### Fixed

- Mobile layout: the actions of a scheduled task stay on one row and the task edit, retry and thread sit in a
  labelled menu, the runs have a previous / next pager below the result, option pickers no longer overflow a phone,
  a narrow artifact panel keeps its reload button, the slide presenter brings its controls back on a touch, and a
  long banner message wraps instead of crushing the text.
- Drafting a task from a message now shows its progress, and form skeletons are visible in dark mode.

### Security

- Twig is updated to 3.32.1, which carries a security fix.

## [0.5.0] - 2026-12-20

### Added

- **Artifacts**: Ada makes documents, slide decks, interactive HTML pages, SVG images and Mermaid diagrams that open
  in a panel beside the conversation. An artifact keeps living: Ada changes it by targeted edits, every change is a
  version that can be read again and restored, and you edit it by hand (a rich editor for documents and slides, a
  code editor for pages, images and diagrams). A page runs isolated from Ada and from the network.
- **Library**: a new section lists everything Ada made for you, artifacts and generated files alike, with the storage
  space it takes. See [`advanced.artifacts`](docs/configuration/instance.md#advanced) for the limits.
- A document exports to PDF and Word, a slide deck to PDF and PowerPoint.
- **Scheduled tasks overhaul**:
  - Recurrences from hourly to monthly (several days of the week, the last day of the month), a time zone and an
    end date per task, and a preview of the next runs while you edit.
  - A paged, filterable history, and a page per run (retry, the data that triggered it).
  - A task can notify only when there is something relevant: a run with nothing to report stays silent, is listed
    with its explanation and sends no notification. A task can also keep a notebook from one run to the next.
  - The state of a running task shows live, the cards show the trigger and the next run, and an "Upcoming" view
    lists what is about to run.
  - Replying to a result opens a conversation that quotes it.
  - Describe a task in a sentence, or choose "Schedule this" on a message, to prefill the form. The draft is written
    on the tier of the conversation and counts against the quota.
- The profile is a list of pages, and a new **Assistant** page holds your instructions and three switches, all on
  by default: generate memory, web requests, and search past conversations.
- Ada can search and read your past conversations (web and direct messages only, never a temporary, shared or
  terminal one) when a private model answers.

### Changed

- **`advanced.utility` is removed** and a `config.json` that still has it fails at `cache:clear`. Titles are written
  by the model of the conversation, and the memory runs on `advanced.memory.model`, else on the default tier's model.
  See [Upgrade to 0.5](UPGRADE.md#upgrade-to-05).
- The reverse proxy must keep the public host in `Host`, or the HTML artifacts lose their charts and diagrams. See
  [Upgrade to 0.5](UPGRADE.md#upgrade-to-05).
- Deleting a conversation no longer deletes the images, sounds, videos and files Ada generated in it: they stay in
  the library, where each one is deleted on its own. A temporary conversation still takes everything it made with it.
- Generated files now count towards a storage space per user (500 MB by default). Once it is full Ada creates
  nothing more until something is deleted from the library.

### Fixed

- The app installed on an iPhone or iPad opens on a splash screen (the Ada mark on its teal background) instead of a
  blank page. Reinstall the app on the home screen for iOS to pick it up.
- Dialogs and sheets stay in place while they animate instead of jumping.
- A scheduled run that used its tools and ended without a text is no longer answered with "no tool result is
  available": the rescue pass now reads the whole turn.

## [0.4.0] - 2026-12-19

### Added

- Each agent tier of `config.json` takes a `surfaces` key (`"web"`, `"cli"`) to choose where it is offered, so a
  small model can be kept out of the `ada` terminal app, or a tier kept for it. Each surface falls back to its own
  default tier. See [`surfaces`](docs/configuration/instance.md#surfaces).

### Fixed

- Ada works with the Mistral API: a tool without arguments is sent with an empty `parameters` object, the replayed
  reasoning is sent as `thinking` parts instead of the `reasoning_content` field Mistral refuses, and the reasoning
  that a tool call round repeated is dropped.
- `ada --update` no longer ends with a "phar internal corruption" error once the update succeeded. The fix applies
  to updates made from a build that contains it: updating to 0.4.0 from an older build still shows the error once,
  harmlessly.

## [0.3.0] - 2026-12-18

### Added

- Ada answers in messaging apps — Mattermost, Telegram and Slack: a direct message to a bot is a conversation of
  the person's own assistant, once they linked their account with a single-use link. Set up in the new
  `channels` section of `config.json` and run by a new `worker-channels` service; tool approvals are buttons
  in the thread, and a platform's `privacy` caps what a conversation held there reads. See
  [Messaging apps](docs/configuration/messaging-apps.md).
- A linked account of a messaging app can receive the notifications in a private message (**Profile → Messaging
  apps**); a platform that is not private is only told that one waits.
- A file joined to a message in a messaging app is read like an attachment of the web app (Slack needs the
  `files:read` scope).
- Writing `stop` in a thread of a messaging app (`/stop` on Telegram) stops the answer being written.
- On Mattermost and Slack, an answer is shown while it is written, and what Ada is doing before that.
- On Mattermost and Slack, Ada answers when it is mentioned in a channel: the thread belongs to who first asked,
  reads what the others wrote in it and nothing personal of anyone (no memory, calendar, connector or
  confirmation). `allowed_channels` keeps mentions to some channels.
- Model profiles for small self-hosted models: `profile: "small"` in a model of `config.json` sets
  `tool_disclosure: "static"` (every tool sent from the first request, so the server's prompt cache is not lost
  when a skill is read), `inline_memory: false`, `compact_prompt: true` and a list of excluded tools (files,
  notification, news). `exclude_tools` also works on its own and replaces the profile's list.
- `ada:ai:warmup --tier=<tier>` sends a tier's shared prompt prefix once, so the first message after a restart of
  the model server does not pay for it.
- Every log record carries the version of Ada.
- Every model call carries a `prompt_cache_key` (one per conversation, its own for a sub-task), so providers that
  honour it, Mistral among them, reuse the prompt prefix instead of billing it again.
- Mistral models answering with reasoning on are read correctly: their `thinking` parts are kept as reasoning
  instead of breaking the answer.
- Dialogs and sheets animate when they close, the model sheet stays open when the reasoning effort changes, and
  the edge swipe back follows the finger.

### Changed

- `ada:debug:prompt` reports the tools and the wording a tier's configuration really sends.

### Fixed

- `ada` no longer freezes when started from a folder synced to the cloud (iCloud on macOS): a file that is not
  downloaded is never read to check whether it is a private key, `@` completion stops after a short time budget,
  and a folder that cannot be opened is skipped quietly.
- On a phone, the keyboard closes when a message is sent, instead of hiding the conversation.
- The new conversation button is gone from the header of a conversation on mobile: it read as an edit button, and
  a new conversation stays one tap away in the sidebar and the command palette.
- The badge on the app icon and the title of the tab show the count of the server, and a conversation and its
  notification are counted once.
- A worker stops quietly when it loses its database connection, instead of failing in a loop.
- A web push subscription that the push service keeps rejecting is purged.
- The gap above the page header is covered in the iOS app.

### Security

- The containers run as an unprivileged user (`www-data`) instead of root: the code is read-only, and only
  the `var` and `media` volumes are writable. The volumes of an existing installation must be handed over
  once, and `config.json` must be readable by that user: see [Upgrade to 0.3](UPGRADE.md#upgrade-to-03).
- The image no longer ships Composer, and the web server executes nothing but the front controller.
- `compose.prod.yaml` drops every Linux capability, forbids gaining new privileges and publishes the port on
  `127.0.0.1` unless `ADA_PORT` says otherwise.
- The PHP and JavaScript dependencies are updated to their patched versions, and FrankenPHP to 1.14.2.

## [0.2.0] - 2026-12-12

### Added

- Memory deduplication: the nightly pass and `ada:memory:maintenance --dedupe` merge facts that say the same
  thing. What a merge removes is archived and can be restored from the theme's "recent merges"
  (`advanced.memory.archive_days`); `ada:memory:audit` reports the duplicates of an account.
- A written note per memory theme, served by `memory_read` and shown on the theme page
  (`advanced.memory.synthesis_chars`).
- A model of its own for the memory (`advanced.memory.model`, the utility model by default), and richer
  notes extracted from conversations without repeating what was already saved.
- A guided interview in place of the fixed onboarding topics, to let the assistant get to know you.
- An optional weekly reflection (`advanced.memory.dream`, off by default, `ada:memory:dream --dry-run`):
  it notices a fact the nightly pass missed, a fact that changed or a habit that keeps coming back. What it
  infers is marked "inferred" and enters the inbox as private.
- Errors of the web interface reach your Sentry project through Ada, with readable stack traces from the
  `ada-sourcemaps.tar.gz` of each release.
- The `ada` client tells the terminal whether it is working, waiting for you or done (OSC 7501), for the
  terminals and multiplexers that show it per tab.
- Pages of the web interface slide when the app itself navigates.

### Changed

- **The production stack no longer terminates TLS.** `compose.prod.yaml` serves plain HTTP on one port
  (`ADA_PORT`, 8080 by default) for the reverse proxy of your choice, instead of obtaining its own
  certificate on ports 80 and 443. Moving from 0.1.0 means replacing the compose file and putting a
  proxy in front: see [Upgrade to 0.2](UPGRADE.md#upgrade-to-02). `.env.prod.example` is gone, the
  installation guide writes `.env` with its secrets in one command and saves the compose file as
  `compose.yaml`, so that no command needs `-f`.
- A redesigned login page, which opens the passkey prompt when the last sign-in used one.
- A sensitive change asks you to confirm your identity in a dialog instead of sending you to the login
  page.

### Fixed

- A malformed chunk in the AI stream replays the turn, or keeps the partial answer, instead of failing it.
- A failed passkey registration is now visible.
- The interface no longer stays on its loading screen when the realtime stream cannot be opened.
- The web push subscription is brought back in step with the server at start.

### Security

- The job queue is signed, and a worker refuses a job it cannot verify. Update while no conversation is
  running: see [Upgrade to 0.2](UPGRADE.md#upgrade-to-02).
- A blocked user is signed out of a web session that is already open.
- `glob`, `minimatch` and `postcss-selector-parser` are updated to their patched versions.

## [0.1.0] - 2026-12-11

First public release.

### Added

- The assistant: streamed chat with tool calls, citations, attachments (images, PDF, text, Office documents), generated
  files and media, projects, favourites, a command palette and scheduled tasks.
- Long-term memory organised in themes, with a privacy level per fact that decides which model may
  read it.
- Temporary conversations: no long-term memory, listed nowhere, deleted 24 hours after the last
  message.
- Sources and integrations: read-only iCal calendars, RSS feeds, MCP connectors (OAuth or static
  headers, a permission per tool) and the built-in weather, news and web search tools.
- The `ada` command-line client: a terminal agent working in a sandboxed workspace, with approvals,
  `/undo`, a print mode for scripts and device sign-in.
- Sign-in with a password, passkeys, TOTP or any OpenID Connect provider, and a recent-sign-in check
  before sensitive changes.
- Scheduled tasks started by the clock, a feed, a calendar or a webhook, and read-only sub-tasks the
  assistant can delegate a long exploration to.
- Optional error reporting to Sentry, inert without a DSN.
- Long shell commands in the client: the last lines a command prints show while it runs, and `shell_run`
  can start one in the background (`shell_output`, `shell_kill`, `/tasks`), stopped as a whole process
  group.
- Any OpenAI-compatible provider, configured in one `config.json`; several tiers, reasoning modes
  and a utility model for internal tasks.
- A production image and `compose.prod.yaml`, database migrations, and the guides to install, update
  and back up an installation.

[Unreleased]: https://github.com/ada-assistant/ada/compare/0.6.0...HEAD
[0.6.0]: https://github.com/ada-assistant/ada/compare/0.5.1...0.6.0
[0.5.1]: https://github.com/ada-assistant/ada/compare/0.5.0...0.5.1
[0.5.0]: https://github.com/ada-assistant/ada/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/ada-assistant/ada/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/ada-assistant/ada/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/ada-assistant/ada/compare/0.1.0...0.2.0
[0.1.0]: https://github.com/ada-assistant/ada/releases/tag/0.1.0
