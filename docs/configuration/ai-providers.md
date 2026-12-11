# AI providers and agent tiers

Ada talks to any OpenAI-compatible endpoint (`/v1/chat/completions`): Mistral, OpenAI, Scaleway,
OVHcloud, OpenRouter, a local Ollama or llama.cpp. You declare the endpoints, the models they serve
and the tiers users choose from, in [`config.json`](config-json.md).

## A provider, a model, a tier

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

- `base_url` is the host root, **without** `/v1`. A trailing `/v1` gives a doubled segment and a 404.
- A server on the Docker host or the local network is reached by an address the `php` and worker
  containers can resolve, not `127.0.0.1`.
- With several tiers, the chat and each scheduled task let the user pick one. `default` marks the tier
  used otherwise.
- `quota_multiplier` weights what a tier costs against the [monthly quota](../administration.md#token-quotas).
- `privacy` decides which memory a model may read: see [`privacy`](config-json.md#privacy).

To let users choose how much a model thinks, declare its [`reasoning`](config-json.md#reasoning)
modes. To run titles and memory on a cheaper model, name it in
[`advanced.utility`](config-json.md#the-utility-model).

## Image, audio and video

One model per kind of media, flagged with `modalities.output`. The fields are described in the
[reference](config-json.md#image-audio-and-video-generation).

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

Only one model can output audio: a voice or a music model, not both.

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
