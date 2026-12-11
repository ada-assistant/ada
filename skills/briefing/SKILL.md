---
name: briefing
description: "Morning briefing (agenda, weather, news) or evening preview of tomorrow. Set one up, or run it now."
tools:
  - schedule_create
  - schedule_edit
  - schedule_list
  - schedule_delete
---

# Briefing Skill

A briefing is a **recurring scheduled task** that composes one concise summary and delivers it as the
scheduled task's end-of-run notification (a push teaser + the full text by email, and in the
dedicated Scheduled tasks channel). Two variants:

| Variant | Default slot | Content |
|---|---|---|
| **Morning briefing** | `08:00` | today's **agenda** (`calendar_list_events`), **weather** (`weather_forecast`) and **news**, national and local (`news_headlines`) |
| **Evening preview** | `21:00` | **tomorrow's** agenda and weather, to prepare before bed — no news |

The skill has **two phases**:

1. **Set up** the routine (interactively, in the chat) — resolve every detail and create the task.
2. **Compose** the briefing (what the routine's prompt executes later, on its own).

---

## Phase 1 — Set up the routine (in the chat)

The task runs later with **no conversation history and no way to ask the user anything**. So the
routine's prompt must be **entirely self-contained**: resolve every detail now and embed it.

### 1. Resolve the schedule

Agree with the user on:

- **Variant** — morning briefing or evening preview (both can coexist as two tasks).
- **Delivery time** — the variant's default slot if unspecified.
- **Timezone** — prefer the user's own IANA timezone (from memory); otherwise ask.
- **Days** — daily by default → cron `0 8 * * *` (morning) or `0 21 * * *` (evening), adjusting the
  hour. Weekdays only → `0 8 * * 1-5`.

### 2. Resolve the inputs (from memory first, then ask)

The "What Ada knows about the user" section may not be inlined: call `memory_read` if you need it.

- **Location** (for the weather, and for the morning briefing doubling as the local-news town) — a
  city name is enough. If absent from memory, ask for it and save it with `memory_save` (e.g.
  "Lives in Nantes").
- **Country** (morning briefing only, for the news) — convert to a lowercase ISO 3166-1 alpha-2 code
  (France → `fr`, United States → `us`, Germany → `de`). If unknown, ask; optionally save it with
  `memory_save` ("Reads news for: France (fr)").
- **Calendar** — the agenda only works if the user has at least one calendar connected. If
  `calendar_list_events` is not available, tell the user the routine will skip the agenda until they
  add a calendar (Menu → Calendars).

### 3. Create the task

Build a **self-contained prompt** that embeds the resolved location (and country), then call
`schedule_create` with `title`, that `prompt`, `cron` and `timezone`. See the `schedule` skill for the
call itself.

A good morning routine prompt looks like:

> Produce my daily briefing for today. Follow the `briefing` skill's composition steps.
> Location for the weather and local news: **Grenoble**. Country for the news: **fr**. Format the
> result as concise markdown with `## Agenda`, `## Weather` and `## News` sections (the latter with
> a `### Near you` subsection); skip any section or subsection whose data is unavailable. Write the
> briefing in the user's language.

An evening one:

> Produce my evening preview for tomorrow. Follow the `briefing` skill's composition steps (evening
> preview). Location for the weather: **Grenoble**. Format the result as concise markdown with
> `## Agenda` and `## Weather` sections; skip any section whose data is unavailable.

Compose that routine prompt in the **user's language** (a French user gets a French prompt with
French section headings), so the task later executes and replies in the same language.

After it is created, confirm what was scheduled and **when it will next run** (`next_run_at`) in
plain language and the user's timezone. To change it later, use `schedule_list` then `schedule_edit`;
`schedule_delete` removes it.

---

## Phase 2 — Compose the briefing (executed by the routine)

These are the steps the routine's prompt runs on its due date. Do **not** use `notify_user` here — it
is disabled during scheduled runs; the composed text below **is** the delivered briefing.

> **Output language.** Compose in the language of the task's instruction (the user's language). The
> `##` headings shown in the example below are English **placeholders** — translate them and all prose
> accordingly (French: `## Agenda`, `## Météo`, `## Actualités`).

### 1. Gather everything in one turn

The lookups below are **independent** — none needs the output of another. Emit their tool calls
**together, in a single turn**, rather than one per turn: each extra turn re-sends the whole prompt
to the model, which on a self-hosted backend is the dominant cost of a routine.

### 2. Agenda — `calendar_list_events`

Call `calendar_list_events` with the literal `date: "today"` (morning) or `date: "tomorrow"`
(evening) — never a date you computed or remember: you have no clock, and a guessed date returns
events from the wrong year. Omit `calendar` to aggregate all connected calendars. If the result
carries a `note` saying the range is in the past, call again with the same literal. List each event
with its time, title and location. **If the tool is unavailable** (no calendar connected), omit the
`## Agenda` section entirely — do not error.

### 3. Weather — `weather_forecast`

Call `weather_forecast` with the embedded `location`. **If no location was embedded in this prompt**
(e.g. the task was created from a draft/preset and never customized), call `memory_read` for a saved
city before giving up. **If still no location is known**, skip the `## Weather` section.

- **Morning**: `days: 1`. Report the current conditions (temperature + feels-like, a short
  `condition`, wind) and today's min/max and precipitation.
- **Evening**: `days: 2`, then read the **second** entry of `daily` (index 1 — the first is today,
  already past by this hour). Report tomorrow's min/max, `condition` and precipitation.

Use the units from the tool's `units` field.

### 4. News — `news_headlines` (morning only)

Call `news_headlines(country: ...)` with the embedded country, and — in the same turn, as a second
call — `news_headlines(location: ...)` with the embedded town, if one was embedded. **If no country
was embedded in this prompt**, call `memory_read` for a previously saved country before giving up.

Summarize the top 5 national headlines in the feed's own order, one line each (**headline —
source**), merging the stories listed twice, then a `### Near
you` subsection with 2–3 local headlines if the local call succeeded. **If the local call fails**
(unrecognised town), omit `### Near you` only — still show the national section. **If both calls
fail** (network error), fall back to `web_search` with a query like `top news headlines {country}`
and summarize the results. **If no country is known at all**, skip the `## News` section entirely.

### 5. Assemble the output

Return concise markdown, ready to read at a glance. The example below is in English **for
illustration only** — write yours in the user's language, translating every heading and line:

```
# Daily briefing — {date}

## Agenda
- 09:00 Standup (Work) — Meeting room B
- 13:00 Lunch with Alex

## Weather
Grenoble: 12°C (feels 10°C), light rain, wind 15 km/h. Today 8–16°C, 3 mm rain.

## News
1. **Headline one** — Le Monde
2. **Headline two** — France Info
...

### Near you
- Local headline one — Ouest-France
- Local headline two — Actu.fr
```

The evening preview titles itself `# Evening preview — tomorrow, {date}` and has only the Agenda and
Weather sections (`Grenoble: 8–16°C, light rain expected, 3 mm precipitation.`).

Keep it factual and short. Omit any section whose data is unavailable rather than writing "nothing
to show" for everything — but if **all** sections are empty, say so in one line.
