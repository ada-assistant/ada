# AI providers and agent tiers

Ada talks to Anthropic, OpenAI, Google Gemini and Mistral through their own API, and to any other
server through the OpenAI-compatible one (`/v1/chat/completions`): Scaleway, OVHcloud, OpenRouter, a
local Ollama or llama.cpp. You declare the providers, the models they serve and the tiers users choose
from, in [Administration](instance.md): the Providers, Models and Model picker pages.

## Anthropic, OpenAI, Gemini and Mistral

Give the provider its `type` and its key, nothing else:

```json
{
    "platforms": {
        "claude": { "type": "anthropic", "api_key": "…" },
        "gemini": { "type": "gemini", "api_key": "…" }
    },
    "models": {
        "opus": { "platform": "claude", "model": "claude-opus-5-5" }
    }
}
```

- The Models page suggests the models each of them is known to serve, and fills in what is known of
  the one you pick: whether it reads images, and reasoning levels in the provider's own options. The
  list comes with the release of Ada you run. **A model released since is typed by its name**: it is
  never refused for being unknown.
- The price of a model is not filled in: type it to get [estimated costs](../administration.md).
- `base_url` is only for a proxy or a gateway speaking the same API (`anthropic`, `gemini`, `mistral`).
  The `openai` type takes none: declare an OpenAI-compatible gateway without a `type`.
- The key is required, and checked when you save: an `openai` key starts with `sk-`.
- Changing the `type` of a saved provider, like changing its address, asks for its key again.
- A few options are adapted for you: the output cap goes under the provider's own name, and a sampling
  option (`temperature`) is left out for the models that refuse it (Claude since 4.6, OpenAI's
  reasoning models).
- **The output cap counts the thinking** on Claude, OpenAI's reasoning models and Gemini. The suggested
  reasoning levels therefore carry their own `max_tokens` (16 000 for the middle one, 32 000 for the
  deepest), which wins over `advanced.max_output_tokens`; a level you write yourself should do the same.
  A cap below 2 048 tokens is raised to it on a model that thinks, so a short internal task (a title, a
  memory fold) is not spent entirely on thinking. An answer that still reaches its cap is kept as far
  as it got.
- **OpenAI stores nothing.** Its Responses API keeps every response for thirty days unless told not to:
  Ada sends `store: false` and has the reasoning returned encrypted, to replay it itself during a tool
  round. Put `"store": true` in a model's `options` to have OpenAI keep them.
- On the Claude models that think by themselves, Ada asks Anthropic to drop a reasoning that no longer
  matches the turn rather than refuse the request. This uses the
  `thinking-binding-controls-2026-08-01` beta: a gateway in front of Anthropic has to let it through.
- **Show a Claude model all its tools** (`tool_disclosure: static`, which the Models page proposes for
  them). Anthropic's cache covers the tools first, then the prompt, then the conversation: a tool list
  that grows each time a skill is read would empty the cache, and outdate the reasoning, on every unlock.
- Anthropic's prompt cache is used without any setting, for five minutes. What it served is counted in
  the input tokens of the usage history, as for the other providers. `"cache_retention": "long"` on the
  provider keeps it an hour: a write then costs twice the input price instead of 1.25 times, which pays
  off when people usually answer after more than five minutes, and not when they chat without a pause.
  `"none"` turns the cache off. A gateway in front of Anthropic may not serve the one-hour cache.
- `"region": "EU"` (or `"US"`) on an `openai` provider sends everything to that region of OpenAI
  (`eu.api.openai.com`), media models included. The OpenAI project behind the key has to be set up for
  it. Changing the region asks for the key again.
- Image, audio and video models are served by an `openai` or an OpenAI-compatible provider only (see
  below): Gemini's image endpoint, for instance, is declared as a second provider without a `type`.

## What a provider's cache is kept for

A provider only reuses what it has already read when a request starts with exactly the same bytes: the
tools, then the system prompt, then the conversation. Ada keeps that start identical inside a
conversation: the tools never change during a turn, and a conversation keeps the memory it read on its
first turn, even when a summary is rewritten overnight. What still moves it, once each time:

- the owner changes something the prompt carries: a fact of their memory edited or deleted, an
  integration set up, a connector added, a project edited, a capability switched off, another model or
  reasoning level picked;
- a skill is read on a model left on `tool_disclosure: progressive` (its tools are added at the end);
- a long conversation is summarised, or a turn goes past `context_budget_tokens`.

The `Assistant turn finished` log line carries `cache_hit_ratio`; a warning names the part of the
prompt that changed since the previous turn, or between two requests of the same turn.

## What a conversation sends back

Each turn sends the conversation again: the summary of what was folded, then the later messages as they
were written. An answer goes back with the tool calls it was built on and what they returned (the pages
read, the files a terminal opened), so a follow-up question does not start by reading them again. They
count in the size of the conversation, and the oldest are shortened first when a request goes past
`context_budget_tokens`. The sources they numbered keep their `[n]`: a later answer can cite a page read
three messages earlier, and a new source is numbered after them.

An answer goes back as its text alone when its tools cannot follow it:

- on a scheduled task's channel, where every run stands alone;
- when the conversation moved to a model of another provider since (call identifiers belong to the
  provider that issued them);
- when a `private` model made the calls and a `public` one now answers;
- on a provider of `type: openai`, whose API ties a call to the reasoning it came with.

## A provider, a model, a tier

What the three pages hold, written as the document they edit:

```json
{
    "platforms": {
        "scaleway": { "base_url": "https://api.scaleway.ai", "api_key": "…" },
        "local":    { "base_url": "http://ollama:11434" }
    },
    "models": {
        "small":   { "platform": "scaleway", "model": "mistral-small-3.2-24b-instruct-2506" },
        "thinker": { "platform": "scaleway", "model": "glm-5.2", "options": { "temperature": 0.3 } },
        "home":    { "platform": "local", "model": "qwen3:30b", "privacy": "private" }
    },
    "agents": {
        "fast":    { "model": "small",   "label": "Fast",    "description": "Quick everyday answers", "default": true },
        "expert":  { "model": "thinker", "label": "Expert",  "description": "Deepest reasoning", "quota_multiplier": 3 },
        "private": { "model": "home",    "label": "Private", "description": "Stays on our server", "quota_multiplier": 0 }
    }
}
```

- For an OpenAI-compatible server, `base_url` is the host root, **without** `/v1`. A trailing `/v1` gives a
  doubled segment and a 404.
- A server on the Docker host or the local network is reached by an address the `php` and worker
  containers can resolve, not `127.0.0.1`.
- With several tiers, the chat and each scheduled task let the user pick one. `default` marks the tier
  used otherwise.
- `quota_multiplier` weights what a tier costs against the [monthly quota](../administration.md#token-quotas).
- `privacy` decides which memory a model may read: see [`privacy`](instance.md#privacy).

To let users choose how much a model thinks, declare its [`reasoning`](instance.md#reasoning)
modes. To run the memory on another model, such as a self-hosted one, name it in
[`advanced.memory.model`](instance.md#the-memory-model).

## Image, audio and video

One model per kind of media, flagged with `modalities.output`. The fields are described in the
[reference](instance.md#image-audio-and-video-generation).

### Images

Ada calls `POST <base_url>/v1/images/generations` and reads `data[0].b64_json` or `data[0].url`.

```json
"platforms": {
    "pollinations": { "base_url": "https://gen.pollinations.ai", "api_key": "…" },
    "gemini":       { "base_url": "https://generativelanguage.googleapis.com", "api_key": "…" }
},
"models": {
    "flux": { "platform": "pollinations", "model": "flux.2-pro", "modalities": { "output": ["image"] } }
}
```

OpenAI works the same way with `https://api.openai.com` and `gpt-image-1.5`. Gemini serves images on
another path:

```json
"nano-banana": { "platform": "gemini", "model": "gemini-2.5-flash-image", "modalities": { "output": ["image"] },
                 "path": "/v1beta/openai/images/generations",
                 "options": { "response_format": "b64_json" } }
```

### Audio

Ada calls `POST <base_url>/v1/audio/speech`, OpenAI's text-to-speech. Set the voice in `options`:
voices are specific to each provider.

| Provider | `base_url` | Example model | `options` |
|---|---|---|---|
| OpenAI | `https://api.openai.com` | `gpt-4o-mini-tts` | `voice` (`alloy`, `nova`…), `instructions` for the tone |
| Pollinations | `https://gen.pollinations.ai` | `openai/tts-1`, or a music model such as `elevenlabs/music-v2` | `duration` for music |
| Groq | `https://api.groq.com/openai` | `canopylabs/orpheus-v1-english` | `voice` (`troy`, `hannah`…) |
| Mistral | `https://api.mistral.ai` | `voxtral-mini-tts` | `voice_id` |
| Self-hosted | your server | `kokoro` (Kokoro-FastAPI), LocalAI, vLLM-omni | |

```json
"voice": { "platform": "openai", "model": "gpt-4o-mini-tts", "modalities": { "output": ["audio"] },
           "options": { "voice": "nova" } }
```

Only one model can output audio: a voice or a music model, not both. A voice can also read the answers
aloud: turn on `advanced.voice.read_aloud` (see [Dictation and reading aloud](instance.md#dictation-and-reading-aloud)).

### Transcription

Dictation calls `POST <base_url>/v1/audio/transcriptions`, OpenAI's speech-to-text, with the recording
as a form (`file`, `model`, `response_format: json`, and the user's language as a hint). What you put
in `options` is added to the form: a `language` of your own, a `prompt`, a `temperature`.

| Provider | `base_url` | Example model |
|---|---|---|
| OpenAI | `https://api.openai.com` | `gpt-4o-mini-transcribe`, `whisper-1` |
| Groq | `https://api.groq.com/openai` | `whisper-large-v3-turbo` |
| Mistral | `https://api.mistral.ai` | `voxtral-mini-latest` |
| Self-hosted | your server | Speaches (faster-whisper), LocalAI, vLLM |

```json
"whisper": { "platform": "local", "model": "whisper-large-v3", "privacy": "private",
             "modalities": { "input": ["audio"] }, "quota_cost": 500 }
```

A provider that reports no token usage (Whisper bills by the minute) is billed `quota_cost` per dictation.

### Video

Providers disagree here; Ada accepts three shapes and you point it at the right `path`:

- **A job to poll** (`POST /v1/videos`, the default): OpenRouter (`https://openrouter.ai/api`),
  Gemini's OpenAI layer (`/v1beta/openai/videos`), vLLM-omni.
- **An image-style answer** (`data[0].b64_json` or `data[0].url`): Pollinations serves its video
  models on its images endpoint, LocalAI on `/video`.
- **The video itself** as the body of the answer.

```json
"film": { "platform": "pollinations", "model": "google/veo-3.1-fast", "modalities": { "output": ["video"] },
          "path": "/v1/images/generations" }
```

Durations, resolutions and aspect ratios go in `options`, under each provider's own names.

## A small model you host yourself

A small model on modest hardware spends its time reading the prompt, not writing the answer. Give it a profile so Ada sends less and sends it the same way every time:

```json
"models": {
    "home": { "platform": "local", "model": "qwen3-35b-a3b", "privacy": "private", "profile": "small",
              "options": { "id_slot": 0 } }
}
```

`"profile": "small"` is a shorthand for four settings, each of which you can still write on the model to override it:

| Setting | In `small` | Effect |
|---|---|---|
| `tool_disclosure` | `static` | Every tool is sent from the first request, in a fixed order. With the default `progressive`, reading a skill adds tools, and a server that reuses its cache only on an identical prefix (llama.cpp with a hybrid model) then recomputes the whole conversation. |
| `inline_memory` | `false` | The user's memory is read with a tool instead of being part of the prompt. |
| `compact_prompt` | `true` | A shorter system prompt, the same for every conversation (no date in it). |
| `exclude_tools` | files, notification, news | `csv_create`, `xlsx_create`, `docx_create`, `pdf_create`, `file_create`, `notify_user`, `news_headlines`, `news_search` are never offered, which shortens the prompt by about a third of the tool list. |

Writing `exclude_tools` on the model **replaces** that list. To keep the news tools, or to also drop the image, audio and video tools, spell out the whole list:

```json
"exclude_tools": ["csv_create", "xlsx_create", "docx_create", "pdf_create", "file_create",
                  "notify_user", "image_generate", "audio_generate", "video_generate"]
```

`[]` offers every tool. Exclude a group completely (all the file tools together): a skill that loses only some of its tools still tells the model to use them.

`"static"` sends more tokens on each request. Leave a hosted model that bills per token on `"progressive"`, unless its provider discounts cached input.

With llama.cpp, the first message after a restart pays for the whole prefix. Send it ahead of time:

```bash
docker compose exec php bin/console ada:ai:warmup --tier=private
```

Only what every conversation shares is warmed: a user's own tools and instructions come after it. If you run the server with several slots, pin the chat to one with `"options": {"id_slot": 0}` and send the memory to another through the [memory model](instance.md#the-memory-model)'s own `options` (titles are written with the options of the conversation's model). Start the server with a batch size of 1024 (`-b 1024`): it saves its cache every batch, so a prompt shorter than two batches cannot be resumed from near its end.
