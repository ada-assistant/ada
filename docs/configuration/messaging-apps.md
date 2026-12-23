# Messaging apps

Ada can answer in a chat application: someone writes to a bot there, and gets the answer of their own Ada
— their memory, their calendars, their quota. The applications are set up in Administration → **Messaging apps**
(the [`channels`](instance.md#channels) section of the configuration): switch a platform on and fill in its fields.

| Platform | Key | How Ada receives messages |
|---|---|---|
| Mattermost | `mattermost` | A WebSocket Ada opens to your server: no public URL is needed for messages. |
| Telegram | `telegram` | Long polling: Ada asks Telegram for what is new. No public URL is needed at all. |
| Slack | `slack` | Socket Mode: a WebSocket Ada opens to Slack. No public URL is needed at all. |

The `worker-channels` service of the compose file runs everything the platforms need. It idles when
no platform is switched on, and restarts by itself when the page is saved.

## What a person sees

1. They send a direct message to the bot.
2. The first time, the bot answers with a link, in private. It works once, for ten minutes.
3. Opening it shows a page of Ada: signed in (and having proved who they are in the last 15 minutes),
   they confirm that the account is theirs.
4. From then on, each thread with the bot is one conversation. It appears in the web app, read-only.
   Where a private chat has no threads (Telegram), the chat is one conversation until the person
   sends `/new`.

A linked account is listed in **Profile → Messaging apps**, where it can be unlinked. An account of a
messaging app belongs to one person only: nobody can link an account that is already someone else's.

On Mattermost and Slack the answer is written under the person's eyes: its message is updated every
couple of seconds, and says what Ada is doing while nothing is written yet. On Telegram "typing…" is
shown, and the answer arrives whole.

Writing `stop` in the thread (`/stop` on Telegram, `@ada stop` in a channel) gives up the answer being
written: what was written so far stays.

In the same place, **Notifications** makes Ada also say in a private message what lands in the inbox
(a scheduled task's result, a notice). A platform that is not `"privacy": "private"` is only told that a
notification waits, with a link: its content stays in Ada.

A file joined to a message is read like one attached in the web app: a document becomes text, an
image is seen by a model that has vision, within the limits of `advanced.attachments`. A file Ada cannot
read is refused in the thread, in the words of the web app.

Tools that need a confirmation show two buttons in the thread; only the owner's click counts. A
conversation held in a messaging app cannot create files or media, which only the web app can show.

## In a channel

On Mattermost and Slack, Ada also answers where several people write: add the bot to a channel and
mention it (`@ada …`). It answers in the thread of that message, and reads what was written in the
thread since its last answer, so "is she right?" makes sense. Messages that do not mention it are not
answered.

A thread in a channel is not anyone's own assistant:

- It belongs to **who first mentioned Ada in it**, and it is that person's quota that every answer
  spends, whoever asks. Any other person with a linked account can go on in the thread; someone who
  has none is sent the link in private, as in a direct message.
- Ada knows nothing personal there: no memory, no instructions, no calendar, feed, connector or
  scheduled task, and no tool that needs a confirmation. It can search the web, read a page, give the
  weather or the news.
- The thread appears in its owner's web app, read-only, **with what their colleagues wrote in it**.
  Nothing said there ever feeds the owner's memory.
- When the owner unlinks their account or is blocked, the thread is closed: the next person who
  mentions Ada in it opens their own.

A thread answers 20 questions per 10 minutes at most. `allowed_channels` (a list of the platform's
channel ids) keeps mentions to some channels; direct messages are not concerned.

```json
"mattermost": { "base_url": "…", "bot_token": "…", "allowed_channels": ["kx9…", "4hq…"] }
```

Telegram groups are not answered: by default Telegram does not show a bot the messages that mention it.

## Privacy

Every answer is sent to the platform. By default a platform is `"privacy": "public"`: a conversation
held there reads only what is marked public in the memory, whatever the model. Set
its privacy to private (`"privacy": "private"`) for a platform you host and trust like Ada itself; the conversation then reads
what its model may read. See [privacy levels](ai-providers.md).

## Mattermost

The fields of the page, and the entry they write:

```json
"channels": {
    "mattermost": {
        "base_url": "https://chat.example.com",
        "bot_token": "…",
        "privacy": "private"
    }
}
```

| Key | Default | |
|---|---|---|
| `base_url` | required | The address of your Mattermost server, as Ada reaches it. |
| `bot_token` | required | The access token of the bot account. |
| `allowed_channels` | every channel the bot is in | Channel ids where a mention is answered: see [In a channel](#in-a-channel). |
| `privacy` | `public` | `private` for a server you host: see [Privacy](#privacy). |

### On the Mattermost side

1. **System Console → Integrations → Bot Accounts**: set *Enable Bot Account Creation* to true.
2. **Integrations → Bot Accounts → Add Bot Account**: name it (`ada`), keep the role **Member**, and
   copy the token it shows once. It does not expire.
3. Add the bot to the teams whose members may write to it, and to the channels where it may be mentioned.
4. Mattermost calls Ada when someone clicks a button, at `https://<ADA_DOMAIN>/webhooks/channels/mattermost`.
   If Ada has a private address, allow it: **System Console → Environment → Developer → Allow untrusted
   internal connections to** (`AllowedUntrustedInternalConnections`), with Ada's host name. Without it the
   buttons answer nothing and Mattermost logs `address forbidden`.

A bot account is switched off when the account that created it is deactivated, unless
`DisableBotsWhenOwnerIsDeactivated` is false.

### Apply and check

Save the page, then:

```bash
docker compose exec php php bin/console ada:config:show   # "Messaging apps: mattermost"
docker compose logs -f worker-channels
```

Then send a direct message to the bot. If nothing answers, the logs of `worker-channels` say why: a
wrong token or address stops the `mattermost` listener, which is started again every 30 seconds at most.

## Telegram

```json
"channels": {
    "telegram": { "bot_token": "123456:ABC…" }
}
```

| Key | Default | |
|---|---|---|
| `bot_token` | required | The token BotFather gave for the bot. |
| `privacy` | `public` | Telegram is not yours: leave it public unless you accept that private memories are sent there. |

### On the Telegram side

1. Talk to [@BotFather](https://t.me/BotFather): `/newbot`, a name, then a username ending in `bot`. It
   answers with the token.
2. `/setcommands` for that bot, with one line: `new - Start a new conversation`.
3. Nothing to open on your side: Ada calls `api.telegram.org`, Telegram never calls Ada.

People then open the bot's chat and press **Start**. Answers arrive as messages of their own, with
"typing…" shown while Ada works. Only private chats are answered: in a group the bot stays silent.

One bot, one Ada: a token used by two installations at once makes Telegram refuse both (`Conflict` in
the logs of `worker-channels`). The token is part of every address Ada calls; it is never written to a log.

## Slack

```json
"channels": {
    "slack": { "bot_token": "xoxb-…", "app_token": "xapp-…" }
}
```

| Key | Default | |
|---|---|---|
| `bot_token` | required | The *Bot User OAuth Token* of the app (`xoxb-…`). |
| `app_token` | required | An *App-Level Token* with the `connections:write` scope (`xapp-…`): it opens the connection. |
| `team_id` | the app's workspace | Events of any other workspace are ignored. |
| `allowed_channels` | every channel the app is in | Channel ids (`C…`) where a mention is answered: see [In a channel](#in-a-channel). |
| `privacy` | `public` | Slack is not yours: leave it public unless you accept that private memories are sent there. |

### On the Slack side

Create the app **in the workspace that will use it**, at <https://api.slack.com/apps> → *Create New App* →
*From scratch*. An app that stays in the workspace where it was created is an internal app: Slack does not
apply to it the reduced limits of apps distributed outside the Marketplace.

1. **Socket Mode**: enable it. Slack asks for an app-level token: create one with `connections:write`.
   That is `app_token`.
2. **OAuth & Permissions → Bot Token Scopes**: `chat:write`, `im:history`, `im:write`, `channels:history`,
   `groups:history`, `mpim:history`, `users:read` (the names of who wrote in a thread), `files:read` (the
   files joined to a message).
3. **Event Subscriptions**: enable, then *Subscribe to bot events*: `message.im`, `message.channels`,
   `message.groups`, `message.mpim`.
4. **Interactivity & Shortcuts**: enable (no URL is asked in Socket Mode). It carries the clicks of the
   approval buttons.
5. **App Home → Show Tabs**: tick *Allow users to send Slash commands and messages from the messages tab*,
   or nobody can write to the app.
6. **Install to Workspace**, then copy the *Bot User OAuth Token*: that is `bot_token`.

People then find the app under *Apps* and write to it. Each message opens a thread, where Ada answers;
replying in that thread continues the same conversation. In a channel the app answers when it is
mentioned, once it was added to the channel (`/invite @ada`): see [In a channel](#in-a-channel).

An app distributed to other workspaces without being listed in the Marketplace may read a thread once
a minute only: Ada then answers a mention late, or without the thread's context.
