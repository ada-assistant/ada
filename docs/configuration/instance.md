# Instance configuration

The AI providers, the models, the tiers, web search, single sign-on, the messaging apps and the limits
are set in the web interface: account menu → **Administration**, by an
[administrator](../administration.md#administrators). There is no configuration file.

| Page | Section of the document | |
|---|---|---|
| Providers | [`platforms`](#platforms) | The inference servers and their keys. |
| Models | [`models`](#models) | What a provider serves, and how to talk to it. |
| Model picker | [`agents`](#agents) | The tiers people choose from. |
| Web search | [`web_search`](#web_search) | The Tavily key. |
| Single sign-on | [`sso`](#sso) | OpenID Connect providers. |
| Messaging apps | [`channels`](#channels) | Mattermost, Telegram, Slack. |
| Advanced | [`advanced`](#advanced) | Limits, the memory, sub-tasks, backups. |

Behind the pages is one JSON document, kept encrypted in the database. Its sections and keys are the
ones described below, and every one of them is a field of its page. The few values a provider
defines (a model's call options, the options of a reasoning level, the sampling of the memory) are
written as JSON, as in the examples here.

A conversation needs one provider, one model and one tier, added in that order. Until then the chat
says the assistant is not configured yet.

## Saving

- A change applies **from the next message**: nothing to restart by hand. The web server reads the
  configuration at each request; the workers stop after their current message and Docker starts them
  again within seconds. Limits of the Advanced page, the connections of the messaging apps and the
  backup schedule take effect after that restart.
- The whole configuration is checked at each save. A provider still used by a model, a model still
  used by a tier or an unknown key is refused, with a message that names the key.
- When two administrators edit at once, the second save is refused: reload the page and do it again.
- A secret (an API key, a client secret, a bot token) is written and never shown again. Leave its
  field empty to keep the stored one. When the address of an entry (a provider's `base_url`, an SSO
  `issuer`) moves to another server, its secret has to be typed again.

From the console, `ada:config:show` prints what the instance runs on, without any secret, and
`ada:config:show --json` the stored document without its secrets:

```bash
docker compose exec php php bin/console ada:config:show
```

## The document

```json
{
    "platforms": {
        "scaleway": { "base_url": "https://api.scaleway.ai", "api_key": "" },
        "tiny":     { "base_url": "http://tiny:8080" }
    },
    "models": {
        "small":   { "platform": "scaleway", "model": "mistral-small-3.2-24b-instruct-2506" },
        "qwen":    { "platform": "scaleway", "model": "qwen3.6-35b-a3b", "options": { "temperature": 0.7 } },
        "thinker": { "platform": "scaleway", "model": "glm-5.2", "options": { "reasoning_effort": "high" } },
        "qwen4b":  { "platform": "tiny", "model": "qwen3-4b" }
    },
    "agents": {
        "fast":   { "model": "small",   "label": "Fast",   "description": "Quick everyday answers", "quota_multiplier": 1, "default": true },
        "medium": { "model": "qwen",    "label": "Medium", "description": "Balanced speed and depth", "quota_multiplier": 2 },
        "expert": { "model": "thinker", "label": "Expert", "description": "Deepest reasoning", "quota_multiplier": 3 }
    },
    "web_search": { "api_key": "" },
    "sso": {
        "authelia": { "issuer": "https://auth.example.com", "client_id": "ada", "client_secret": "" }
    },
    "advanced": {
        "memory": { "model": "qwen4b" },
        "max_tool_calls": 20,
        "context_budget_tokens": 128000
    }
}
```

The name of a provider, a model, a tier or an SSO provider is chosen when it is added and cannot be
changed afterwards: the rest of the configuration refers to it.

## `platforms`

The **Providers** page: named providers. The name is yours; models refer to it.
**Test** on a saved provider asks it for its models with the stored key.

| Field | Required | |
|---|---|---|
| `type` | No | `anthropic`, `openai`, `gemini` or `mistral` for a provider served through its own API; left out (or `generic`) for any OpenAI-compatible server. See [AI providers](ai-providers.md). |
| `base_url` | Without a `type` | The endpoint's host root, e.g. `https://api.scaleway.ai`, **without** `/v1`: Ada appends `/v1/chat/completions` itself. With a `type` it is only for a proxy speaking the provider's API, and `openai` takes none. |
| `api_key` | With a `type` | Sent the way the provider expects it. Leave it empty for an OpenAI-compatible endpoint that needs none. |
| `region` | No | `openai` only: `EU` or `US`, the region of OpenAI the requests go to. |
| `cache_retention` | No | `anthropic` only: `short` (five minutes, the default), `long` (one hour) or `none`. |

## `models`

The **Models** page: named models. The name is yours; tiers refer to it. Every key below is a field
of the model's form; `options`, and the options of a reasoning level, are written as JSON since they
are whatever the provider accepts.

| Field | Required | |
|---|---|---|
| `platform` | **Yes** | A key of `platforms`. |
| `model` | **Yes** | The provider's model name, e.g. `glm-5.2`. |
| `options` | No | Sent with every request to this model. See [`options`](#options). |
| `reasoning` | No | The model's reasoning modes. See [`reasoning`](#reasoning). |
| `privacy` | No | `"public"` (default) or `"private"`. See [`privacy`](#privacy). |
| `modalities` | No | What the model reads and makes. Text in, text out by default. See [`modalities`](#modalities). |
| `context_budget_tokens` | No | Overrides `advanced.context_budget_tokens` for this model. `0` turns the guard off for it. |
| `inline_memory` | No | `false` keeps the user's memory out of the system prompt: the model reads it with a tool instead, and the prompt stays identical from one conversation to the next. For a self-hosted server that caches the prompt. `true` by default. |
| `profile` | No | `"standard"` (default) or `"small"`: a preset for a model that struggles with a long prompt, typically one you host yourself. `"small"` means `tool_disclosure: "static"`, `inline_memory: false`, `compact_prompt: true`, and no file creation (`csv_create`, `xlsx_create`, `docx_create`, `pdf_create`, `file_create`), notification (`notify_user`) or news (`news_headlines`, `news_search`) tools. Any of those keys written on the model wins over the preset. |
| `tool_disclosure` | No | `"static"` sends every tool from the first request, in a fixed order, instead of adding a skill's tools once the model has read it. For a server whose prompt cache is lost whenever the tool list changes (a hybrid model). It costs more tokens per request, so leave a hosted, per-token model on `"progressive"` unless its provider discounts cached input. |
| `compact_prompt` | No | `true` uses a shorter system prompt: the same rules in a quarter of the room, without the guidance on how to answer, format and search that a hosted model reads, and without the day the conversation started (the model asks its date tool). The terminal sends its own short variant to such a model. |
| `exclude_tools` | No | Names of tools this model is never offered, for example `["image_generate", "video_generate"]`. Written on a model, it **replaces** the list of its profile (`"small"` has one, see `profile`): repeat the ones you still want out, or use `[]` to offer every tool. Exclude a whole group, such as all the file tools: a skill whose tools are all excluded disappears from the catalogue, one that loses only some keeps instructions for tools the model cannot see. Unknown names are ignored. |
| `price` | No | What the model costs, to estimate the [usage history](../administration.md#usage-and-costs). See [`price`](#price). |
| `path`, `quota_cost`, `quota_multiplier` | No | For a model that generates media only. See [Image, audio and video generation](#image-audio-and-video-generation). |

### `options`

Every key is copied as it is into the body of the request, so anything your endpoint accepts works:

```json
"thinker": {
    "platform": "scaleway",
    "model": "glm-5.2",
    "options": { "temperature": 0.3, "top_p": 0.9, "reasoning_effort": "high" }
}
```

A model's `options` win over Ada's defaults, `max_tokens` included (`advanced.max_output_tokens`).
Only `stream_options.include_usage` is always on: the token quota is counted from it. An endpoint that
ignores that option is not counted against the quota.

### `price`

Per million tokens, in the currency of the instance (`advanced.usage.currency`); nothing is converted.

```json
"price": { "input": 3, "output": 15, "cached_input": 0.3 }
```

`input` and `output` go together; `cached_input` defaults to `input`. A model that generates media
takes `{ "unit": 0.04 }` instead, the price of one generation. Without a price, the history counts the
tokens and shows no cost. It does not change the quota.

### `privacy`

`"private"` is a statement of trust: a model you vouch for, wherever it runs. A model left unmarked is
`"public"`.

```json
"models": {
    "home":  { "platform": "ollama", "model": "qwen3-30b", "privacy": "private" },
    "cloud": { "platform": "scaleway", "model": "mistral-small-3.2-24b-instruct-2506" }
}
```

- Every fact in a user's memory is private until its owner publishes it. A tier on a `public` model
  reads the published facts only; a tier on a `private` model reads all of them.
- The files and the shell of a machine connected with the [`ada` CLI](../cli.md) go to `private`
  models only, unless the device's owner allows public ones.
- The [memory model](#the-memory-model) is not concerned: it reads whole conversations whatever its
  `privacy`.

### `reasoning`

The reasoning modes a model offers, named as you like: the **Reasoning levels** of the model's form,
one block per level, in the order of the picker. Each carries the options it sends, since the
parameter differs from one provider to the next:

```json
"thinker": {
    "platform": "scaleway",
    "model": "glm-5.2",
    "reasoning": {
        "off":      { "label": "Off",      "options": { "reasoning_effort": "none" } },
        "balanced": { "label": "Balanced", "default": true, "options": { "reasoning_effort": "medium" } },
        "deep":     { "label": "Deep", "description": "Slowest, most thorough", "options": { "reasoning_effort": "high" } }
    }
}
```

| Field | Default | |
|---|---|---|
| `label` | the mode's key | Shown in the picker. |
| `description` | none | Shown under the label. |
| `options` | `{}` | Sent when the mode is selected. They replace the same-named keys of the model's `options` whole. |
| `default` | the first mode | `true` on the mode that applies until someone picks another. One mode at most. |
| `internal` | the default mode | `true` on the mode used for titles and memory. One mode at most; make it a cheap one. |

A mode's key is made of lowercase letters, digits and hyphens. The modes are listed in the order
they are declared. With one mode, no picker is shown and the mode always applies.

| Provider | Typical options |
|---|---|
| Scaleway, OVHcloud, most hosted endpoints | `{"reasoning_effort": "none"}`, `"low"`, `"medium"`, `"high"` |
| Qwen on vLLM or Ollama | `{"chat_template_kwargs": {"enable_thinking": false}}` and `true` |

### `modalities`

```json
"models": {
    "large": { "platform": "mistral", "model": "mistral-large-latest",
               "modalities": { "input": ["text", "image"], "output": ["text"] } },
    "flux":  { "platform": "pollinations", "model": "flux.2-pro",
               "modalities": { "output": ["image"] } }
}
```

| Key | Values | |
|---|---|---|
| `input` | `text`, `image`, `audio` | Must include `text`. With `image`, the tiers on this model accept image attachments. `audio` stands alone (`["audio"]`, text out): it declares the [transcription model](#dictation-and-reading-aloud). |
| `output` | `text`, `image`, `audio`, `video` | One value. A model that outputs anything but text generates media: it cannot back a tier, be the memory model or declare `reasoning`. One model per kind of output at most. |

### The memory model

The memory pipeline (extraction, filing, the written notes, the working summary) runs on the default
tier's model, unless `advanced.memory.model` names another one. Conversation titles and the drafts of
scheduled tasks are not concerned: they run on the model of the conversation they belong to.

```json
"models": {
    "small":  { "platform": "scaleway", "model": "mistral-small-3.2-24b-instruct-2506" },
    "qwen4b": { "platform": "tiny", "model": "qwen3-4b" }
},
"agents": {
    "fast": { "model": "small", "label": "Fast", "default": true }
},
"advanced": {
    "memory": { "model": "qwen4b" }
}
```

It is never offered as a choice to users and nothing it does counts against a quota. Long-term memory
is better served by a capable model (about 30B parameters) with its reasoning switched off.

### Image, audio and video generation

A model whose `modalities.output` is `image`, `audio` or `video` gives the assistant the matching
tool. Without one, the tool is not offered.

```json
"flux": { "platform": "pollinations", "model": "flux.2-pro", "modalities": { "output": ["image"] },
          "options": { "size": "1024x1024" }, "quota_cost": 2000 }
```

| Field | Default | |
|---|---|---|
| `path` | see below | The API path appended to the platform's `base_url`, e.g. `/v1beta/openai/images/generations`. |
| `options` | `{}` | Sent in the request body: a voice, a duration, a size. |
| `quota_cost` | `0` | Output tokens billed for one generation when the provider reports no usage. At `0` such a generation is free. |
| `quota_multiplier` | `1` | Weights the usage a provider does report. |

| `output` | Default path |
|---|---|
| `image` | `POST /v1/images/generations` |
| `audio` | `POST /v1/audio/speech` |
| `video` | `POST /v1/videos`; Ada waits at most five minutes for a video |

The prompt goes to the provider whatever the `privacy` of the conversation's model.
[AI providers](ai-providers.md#image-audio-and-video) has examples per provider.

### Dictation and reading aloud

Two controls of the chat appear only when the instance has the model behind them.

- **Dictation** (a microphone in the message box) needs a transcription model: the one entry whose
  `modalities.input` is `["audio"]`. The browser records, Ada sends the recording to
  `POST <base_url>/v1/audio/transcriptions` and puts the text in the message box for the user to
  read before sending. The recording is never stored. Like a media model, it takes `path`, `options`,
  `quota_cost` and `quota_multiplier`, backs no tier, and there is one at most.
- **Read aloud** (under an answer) needs the `audio` model above **and** `advanced.voice.read_aloud`:
  an audio model may be a music model, so you say it is a voice. The audio is kept an hour, so
  listening again costs nothing, and is deleted with its conversation.

```json
"models": {
    "whisper": { "platform": "local", "model": "whisper-large-v3", "privacy": "private",
                 "modalities": { "input": ["audio"] }, "quota_cost": 500 },
    "voice":   { "platform": "openai", "model": "gpt-4o-mini-tts", "modalities": { "output": ["audio"] },
                 "options": { "voice": "nova" }, "quota_cost": 1000 }
},
"advanced": {
    "voice": { "max_seconds": 120, "read_aloud": true, "read_aloud_max_chars": 4000 }
}
```

| `advanced.voice` | Default | |
|---|---|---|
| `max_seconds` | `120` | Longest dictation (5 to 600): the recording stops by itself. |
| `read_aloud` | `false` | Offer "Read aloud" under the answers. Refused without an `audio` model. |
| `read_aloud_max_chars` | `4000` | Longest text read (200 to 20000): a longer answer is read up to the last sentence that fits. |

The `privacy` of these two models is shown, not enforced: while the transcription model is `public`
the message box says the recording goes to an external service, and reading a private model's answer
with a `public` voice asks for a confirmation once per conversation. Declare a server of your own
(faster-whisper, LocalAI, vLLM, Kokoro) as `private` to keep the voice on your side. The browser only
gives a microphone to a page served over HTTPS.

## `agents`

The **Model picker** page: the tiers users choose from, as many as you want, named as you like. They are
offered in the order of the list, which the arrows change.

```json
"agents": {
    "fast": { "model": "small", "label": "Fast", "description": "Quick everyday answers", "quota_multiplier": 1, "default": true }
}
```

| Field | Default | |
|---|---|---|
| `model` | required | A key of `models`. Several tiers may share a model. |
| `label` | the tier's key | Shown in the tier picker. |
| `description` | none | Shown under the label. |
| `quota_multiplier` | `1` | Weights the tokens spent on this tier against the user's monthly quota. `0` makes the tier free. |
| `default` | the first tier | `true` on the tier used when none is selected. One tier at most. |
| `surfaces` | `["web", "cli"]` | Where the tier is offered: `"web"` (the web app, scheduled tasks and messaging apps) and/or `"cli"` (the `ada` terminal app). |

A tier's key is made of lowercase letters, digits and hyphens.

### `surfaces`

Use it to keep a model out of the place it does not suit, for example a small model that cannot drive the CLI's tools:

```json
"agents": {
    "fast":   { "model": "small", "default": true, "surfaces": ["web"] },
    "medium": { "model": "large" },
    "local":  { "model": "selfhosted", "surfaces": ["cli"] }
}
```

- Every surface needs at least one tier, or the save is refused.
- The default of a surface is the tier marked `default` when that surface offers it, else the first tier it offers. Above, the CLI's default is `medium`.
- A tier a surface does not offer is never refused: a stored choice (an old conversation, the CLI's saved model, a profile default) falls back to the surface's default, like a tier that was removed.
- [`advanced.subagent.tier`](#advancedsubagent) is not filtered: it may name any tier.

## `web_search`

The **Web search** page.

```json
"web_search": { "api_key": "" }
```

A [Tavily](https://tavily.com) API key. The assistant has no web search until it is set.

## `sso`

The **Single sign-on** page. Sign-in through OpenID Connect providers (Authelia, Keycloak, Authentik…). Each entry adds a
"Continue with…" button to the login page.

```json
"sso": {
    "authelia": {
        "issuer": "https://auth.example.com",
        "client_id": "ada",
        "client_secret": "…",
        "label": "Authelia",
        "link_by_email": true,
        "auto_create": false,
        "allow_private_network": false
    }
}
```

The entry's name is the provider's id: lowercase letters, digits and hyphens. It is part of the
callback URL and stored with every linked account, so **removing a provider and adding it again under
another name unlinks the accounts that signed in through it**.

| Key | Default | |
|---|---|---|
| `issuer` | required | The provider's public address, `https://` only (`http://localhost` aside). An account linked to the provider is linked under this address: once it changes, those accounts sign in another way and link the provider again from their profile. |
| `client_id`, `client_secret` | required | The client declared on the provider. The provider stays hidden until both are set. |
| `label` | the id, capitalised | The text of the button. |
| `link_by_email` | `true` | A first sign-in is attached to the Ada account with the same e-mail address, if the provider says the address is verified and the account has no other way to sign in (one created with `--sso-only`). An account with a password or a passkey links the provider from its profile. |
| `auto_create` | `false` | A first sign-in with no matching account creates one. Turn it on only if everyone the provider knows may use Ada. |
| `allow_private_network` | `false` | Accepts a provider on a private address (LAN, Docker network). |

On the provider, declare Ada as a confidential client using the authorization code flow with PKCE
(`S256`), the scopes `openid profile email`, and the redirect URI
`https://<ADA_DOMAIN>/api/web/login/sso/<id>/callback`. With Authelia:

```yaml
- client_id: ada
  client_name: Ada
  client_secret: '$pbkdf2-sha512$…'          # the digest of the secret you typed in Administration
  public: false
  authorization_policy: two_factor
  require_pkce: true
  pkce_challenge_method: S256
  redirect_uris:
    - https://ada.example.com/api/web/login/sso/authelia/callback
  scopes: [openid, profile, email]
  response_types: [code]
  grant_types: [authorization_code]
  token_endpoint_auth_method: client_secret_basic
  userinfo_signed_response_alg: none
```

A user removed from the provider keeps their open Ada session until you
[block the account](../administration.md#users).

## `channels`

The **Messaging apps** page. The chat applications Ada answers in, one entry per platform. Each platform has its own keys, plus
`privacy` (`public` by default); they are described in [Messaging apps](messaging-apps.md).

```json
"channels": {
    "mattermost": { "base_url": "https://chat.example.com", "bot_token": "…", "privacy": "private" }
}
```

A token set here never reaches the application cache. A name no platform answers to is reported by
`ada:config:show` and by the logs of `worker-channels`.

## `advanced`

The **Advanced** page. All optional: an empty field keeps the default, which the page shows under
each one.

| Key | Default | |
|---|---|---|
| `max_tool_calls` | `20` | Tool rounds one turn of a chat may make: past it, the model is asked for its answer and says where it stopped. A terminal has its own (`device.max_tool_calls`). |
| `max_output_tokens` | `8192` | Length cap of an answer (`max_tokens`). What a model thinks before answering counts in it. |
| `http_timeout` | `90` | Seconds to wait for the model provider. |
| `streaming_flush_interval` | `0.08` | Seconds between two updates of a streamed answer. |
| `context_budget_tokens` | `128000` | What one request may weigh. It is the number the context gauge of a conversation counts against, and it drives two things: a conversation is summarized once its messages take 60% of it (see `memory.buffer_tokens`), and a request that goes past it has its oldest tool results shortened. Its ceiling is technical, 60-70% of the context window of the model; below that it is a choice between how much of a conversation the model keeps word for word and what each turn costs. Set it for your **smallest** model here and give a larger one its own value under `models`: a model with a window of a million tokens left at the default folds its conversations as early as a small one. `0` disables the guard. |
| `context_keep_tool_results` | `3` | The most recent tool results that are never shortened. |
| `attachments.max_file_size_mb` | `10` | Largest file a user can attach. The image accepts 12 MB a file at most. |
| `attachments.max_per_message` | `5` | Files in one message (10 at most). |
| `attachments.max_total_mb` | `30` | All the files of one message together (40 MB at most). |
| `attachments.max_extracted_chars` | `24000` | Characters of text kept from one attached document. |
| `artifacts.max_content_kb` | `512` | Largest source one version of an artifact may hold. |
| `artifacts.max_versions` | `50` | Versions kept for one artifact; older ones are dropped. |
| `artifacts.max_file_chars` | `400000` | Characters of text kept from a document imported into the library (1000 to 2000000); what is past it is neither read nor searched. |
| `artifacts.max_storage_mb` | `500` | Storage space of one user: every kept version of their artifacts, the documents they imported, plus the files and media Ada generated for them. |
| `triggers.max_runs_per_day` | `24` | Runs a feed, calendar or webhook may start for one scheduled task over 24 hours (1 to 1000). Past it the task is switched off and its owner notified. |
| `backup.schedule` | none | A cron expression (server time) that makes Ada create a [backup](../backup.md) by itself, e.g. `0 2 * * *`. Without it, nothing is backed up automatically. |
| `backup.keep` | `7` | Archives kept in the backup directory; older ones are deleted after a successful backup (1 to 365). |
| `audit.retention_days` | `365` | Days a line of the [audit journal](../administration.md#audit-journal) is kept (30 to 3650). |
| `audit.store_ip` | `true` | Whether the journal keeps whole IP addresses. `false` keeps them truncated. |

### `advanced.usage` and `advanced.quota`

| Key | Default | |
|---|---|---|
| `usage.currency` | `EUR` | Three-letter code the prices of the models are written in. |
| `usage.alert_threshold` | `80` | Percent of a monthly quota at which its owner is warned, once a month. `0`: never. |
| `usage.retention_months` | `24` | Months of [usage history](../administration.md#usage-and-costs) kept (3 to 120). |
| `quota.default_input` | `5000000` | Monthly input tokens a new account starts with. |
| `quota.default_output` | `1000000` | Monthly output tokens a new account starts with. |

### `advanced.subagent`

The assistant can hand a research that needs many reads to a sub-task, which returns one report.

| Key | Default | |
|---|---|---|
| `tier` | the default tier | The tier sub-tasks run on. Pick a cheap one: its `quota_multiplier` is what a delegation costs. |
| `max_delegations` | `3` | Delegations one turn may make (1 to 10). |
| `max_tool_calls` | `10` | Tool rounds one sub-task gets (1 to 20). |
| `max_output_tokens` | `4096` | Length cap of a report. |
| `direct_reads` | `3` | Web pages and feeds a scheduled task may read itself; a further read is refused and it has to delegate (0 to 20). |
| `max_duration` | `600` | Seconds a turn may spend delegating (900 at most). |

### `advanced.memory`

| Key | Default | |
|---|---|---|
| `keep_recent` | `5` | Messages of a conversation a fold always leaves as they are; older ones are folded into a summary that the model reads in their place. |
| `buffer_threshold` | `10` | Messages not yet summarized below which nothing is folded. |
| `buffer_tokens` | `0` | `0` follows the model: a conversation is folded once its messages take 60% of the `context_budget_tokens` of its model, down to 30%, so a model with a large budget keeps a long conversation whole. Any other value is a fixed size above which they are folded, with the count above as a floor. Without a context budget either, the count decides. |
| `fold_chars` | `40000` | Characters of the folded messages the memory model reads in one call; a larger fold takes several calls. Lower it when the memory model has a small window. |
| `max_chars` | `4000` | Characters of long-term memory put in the system prompt. The rest is read on demand. |
| `inline_summary_chars` | `300` | Characters of each theme's summary put in the system prompt. `0` puts it whole. |
| `max_souvenirs` | `40` | Facts put in the system prompt while no theme exists yet. |
| `max_themes` | `30` | Themes the nightly pass may create. `0` disables the pass. |
| `min_facts_per_theme` | `2` | Facts on a new topic before it becomes a theme. |
| `min_facts_per_subject` | `3` | Facts about one precise thing before it gets its own theme. |
| `min_days_per_subject` | `2` | Distinct days those facts must come from. |
| `subject_labels_per_pass` | `60` | Facts examined for a subject per pass. |
| `extractions_per_night` | `5` | Conversations read per user each night. Each one is a model call. |
| `archive_days` | `30` | Days a fact the nightly pass merged away stays restorable from the theme's "recent merges". |
| `synthesis_chars` | `1500` | Longest written note of a theme. A longer one is refused and written again. |
| `model` | the default tier's model | The `models` entry the memory runs on: extraction, filing, the written notes and the working summary. See [the memory model](#the-memory-model). It is never gated on its `privacy`; `/memory` states which level it runs at. |
| `dream` | off | The weekly reflection: the memory reads each person's recent conversations together with what it holds, and notices a fact the nightly pass missed, a fact that changed, or a habit that keeps coming back. `{"enabled": true, "every_days": 7, "conversations": 15}`. What it infers is marked "inferred", enters the inbox as private, and a fact it replaces goes to the archive. Judge it on a real account first: `ada:memory:dream --owner=… --dry-run`. |
| `options` | `{"temperature": 0.1}` | Sampling options of the memory calls. For llama.cpp with a Qwen model, `{"temperature": 0.1, "top_p": 0.8, "top_k": 20}` is a good start. |

### `advanced.device`

Machines connected with the [`ada` CLI](../cli.md).

| Key | Default | |
|---|---|---|
| `call_timeout` | `60` | Seconds a machine gets to answer one tool call. |
| `turn_budget` | `900` | Seconds one turn may spend waiting on a machine's tool calls, all together. Keep it under 1200, after which the queue hands the turn out again. |
| `online_grace` | `45` | Seconds without a sign of life before a machine is treated as offline. |
| `max_tool_calls` | `60` | Tool rounds one turn of a terminal may make: reading, editing and checking a change takes many more than a chat answer. |
| `subtask_tool_calls` | `30` | Tool rounds one sub-task of a terminal gets, instead of `subagent.max_tool_calls`: it explores a project, which takes more than the reads of a scheduled task. |
| `conversation_retention_days` | `30` | Days without activity after which a terminal conversation is deleted from the server, whether or not its owner shared it with the web app (`/share`). |
