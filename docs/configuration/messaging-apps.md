# Messaging apps

Ada can answer in a chat application: someone writes to a bot there, and gets the answer of their own Ada
— their memory, their calendars, their quota. The applications are set up in the `channels` section of
[`config.json`](config-json.md#channels), one entry per platform.

| Platform | Key | How Ada receives messages |
|---|---|---|
| Mattermost | `mattermost` | A WebSocket Ada opens to your server: no public URL is needed for messages. |

The `worker-channels` service of the compose file runs everything the platforms need. It idles when
`channels` is empty.

## What a person sees

1. They send a direct message to the bot.
2. The first time, the bot answers with a link, in private. It works once, for ten minutes.
3. Opening it shows a page of Ada: signed in (and having proved who they are in the last 15 minutes),
   they confirm that the account is theirs.
4. From then on, each thread with the bot is one conversation. It appears in the web app, read-only.

A linked account is listed in **Profile → Messaging apps**, where it can be unlinked. An account of a
messaging app belongs to one person only: nobody can link an account that is already someone else's.

Tools that need a confirmation show two buttons in the thread; only the owner's click counts. A
conversation held in a messaging app cannot create files or media, which only the web app can show.

## Privacy

Every answer is sent to the platform. By default a platform is `"privacy": "public"`: a conversation
held there reads only what is marked public in the memory, whatever the model. Set
`"privacy": "private"` for a platform you host and trust like Ada itself; the conversation then reads
what its model may read. See [privacy levels](ai-providers.md).

## Mattermost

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
| `privacy` | `public` | `private` for a server you host: see [Privacy](#privacy). |

### On the Mattermost side

1. **System Console → Integrations → Bot Accounts**: set *Enable Bot Account Creation* to true.
2. **Integrations → Bot Accounts → Add Bot Account**: name it (`ada`), keep the role **Member**, and
   copy the token it shows once. It does not expire.
3. Add the bot to the teams whose members may write to it.
4. Mattermost calls Ada when someone clicks a button, at `https://<ADA_DOMAIN>/webhooks/channels/mattermost`.
   If Ada has a private address, allow it: **System Console → Environment → Developer → Allow untrusted
   internal connections to** (`AllowedUntrustedInternalConnections`), with Ada's host name. Without it the
   buttons answer nothing and Mattermost logs `address forbidden`.

A bot account is switched off when the account that created it is deactivated, unless
`DisableBotsWhenOwnerIsDeactivated` is false.

### Apply and check

```bash
docker compose exec php php bin/console ada:config:validate   # "Messaging apps: mattermost"
docker compose restart
docker compose logs -f worker-channels
```

Then send a direct message to the bot. If nothing answers, the logs of `worker-channels` say why: a
wrong token or address stops the `mattermost` listener, which is started again every 30 seconds at most.
