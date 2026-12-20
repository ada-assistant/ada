---
name: schedule
description: "Reminders and recurring routines: create, edit, list or delete the user's scheduled tasks."
tools:
  - schedule_create
  - schedule_edit
  - schedule_list
  - schedule_delete
---

# Scheduled Tasks Skill (reminders & routines)

The user can ask you to run something later, once or on a recurring schedule. Each scheduled task
has a **title**, a **prompt** (the self-contained instruction you will execute), and a schedule that
is **either** a cron expression (recurring) **or** a one-off datetime — never both.

At due time the task runs on its own, in a dedicated conversation with **no chat history**: the
prompt must therefore be entirely self-contained. The result of each run is delivered to the user as
a notification.

Tools:

- `schedule_list` — list the user's tasks with their ids, schedules and next run times
- `schedule_create` — create a new recurring or one-off task
- `schedule_edit` — update an existing task
- `schedule_delete` — permanently delete a task

Creating, editing and deleting a task **require the user's approval** the first time in a
conversation, then apply automatically for the rest of that conversation.

## Steps

### 1. Anchor time

Always call `system_datetime` **first** whenever the request involves a relative time ("tomorrow",
"in 2 hours", "next Monday", "every morning") so you resolve it against the real current date/time
and the correct timezone. Prefer the user's own timezone when you know it (from the injected
souvenirs / memory); otherwise ask, or fall back to a sensible default.

### 2. Make the prompt self-contained

There is **no conversation history** when the task runs. The prompt must embed every concrete detail
needed to execute it on its own — location, recipient, account, search criteria, tone, output
format, which tool to use, etc. Resolve missing details **from memory first, then by asking the
user** before creating the task. Bad: "remind me about it". Good: "Remind the user to call Dr. Martin
(dentist) at 04 76 xx xx xx to reschedule the June checkup."

When the user gives you a lasting detail to complete the task (their city, their usual recipient,
their timezone), also save it with `memory_save` so you never have to ask for it again.

### 3. Choose recurring vs one-off (cron XOR run_at)

Provide exactly one of `cron` or `run_at`:

- **Recurring** → `cron`: a 5-field cron expression `minute hour day-of-month month day-of-week`.
  - every day at 8:00 → `0 8 * * *`
  - every Monday at 8:00 → `0 8 * * 1` (day-of-week: 0 or 7 = Sunday, 1 = Monday … 6 = Saturday)
  - weekdays at 9:00 → `0 9 * * 1-5`
  - top of every hour → `0 * * * *`
  - the 1st of the month at 8:00 → `0 8 1 * *`; the last day of the month → `0 8 L * *`

A cron may not fire more than once an hour: a faster one is refused with an error, pick a slower
schedule. For a recurring task that should stop ("every morning until Friday"), pass `ends_at`
(`YYYY-MM-DD`, the last day it runs). Simple crons (every N hours, days of the week, day of the
month) can also be edited from the task's page; any other cron is shown there as a custom
schedule and kept as it is.
- **One-off** → `run_at`: an ISO-8601 datetime, e.g. `2026-06-05T09:00:00`.

Set `timezone` to the relevant IANA name (e.g. `Europe/Paris`, `America/New_York`); it defaults to
the user's timezone (the application's when unknown). When `run_at` carries no offset it is interpreted in `timezone`.

### 3b. Or run on an event instead of the clock

A task can also start when something happens. Pass `trigger` and **no** `cron` / `run_at`:

- `trigger: "feed"` — runs when a followed RSS feed has new articles (checked every 5 minutes; the
  new articles of one check are handed to the prompt together). `source` is the feed's label, omit it
  for every feed.
- `trigger: "calendar"` — runs `minutes_before` (default 15) minutes before an event starts.
  `source` is the calendar's label, omit it for every calendar.

`keywords` (comma-separated) restricts either to articles or events that mention one of them. What
set the run off (article titles and links, the event) is appended to the prompt at run time, so the
prompt says what to do with it ("summarise each new article in two lines"), not what it is. A task
started by a **webhook** (a call from another tool) can only be created by the user, from the
Scheduled tasks page: say so if they ask.

Never refuse to create a task just because a similar one already exists — multiple tasks at the same
time are allowed. An identical active task is not created again: the call returns `duplicate: true`
with the existing `id` — tell the user it already exists.

### 3c. Watches: stay quiet unless there is news

For "tell me if…", "watch…", "warn me when…": create the task with `notify: "when_relevant"` and write
the condition in the prompt ("if the price is under €400, say so; otherwise stay silent"). Each run
that finds nothing is listed in the task's history with its reason, but does not notify. Such a task
compares with what it saw before, so also pass `remember: true`: each run then gets the last result
delivered and a notebook it keeps for itself. Say in the prompt what to note ("note the last price
seen"). Leave both at their defaults (`always`, no memory) for a plain recurring report. The user can
change both from the task's page.

The Scheduled tasks page also has a box to describe a task in a sentence, and a "Schedule this" action on
chat messages: both prepare the form for the user to review. They are not a duplicate to explain; just
create the task when the user asks you to here.

### 4. Create the task

Call `schedule_create` with `title`, `prompt`, and either `cron` or `run_at` (+ `timezone`). On
success it returns the new `id`, `next_run_at` and whether it is `recurring`. Validation problems
(both/neither trigger, invalid timezone, past `run_at`, unparseable datetime) come back as
`{"created": false, "error": "…"}` — read the message, fix the arguments and retry.

### 5. List before editing or deleting

To change or remove a task, call `schedule_list` first to find its `id`. Then:

- `schedule_edit` — pass `id` plus only the fields you want to change (`title`, `prompt`, `cron`,
  `run_at`, `timezone`, `active`, `trigger`, `source`, `minutes_before`, `keywords`, `ends_at`, `notify`, `remember`); omitted fields
  keep their current value. Set `active: false` to
  pause a task, `active: true` to resume it. Changing `cron` clears `run_at` and vice versa.
- `schedule_delete` — pass `id` to permanently remove it.

### 6. Confirm to the user

After a change, tell the user what was scheduled and **when it will next run** (`next_run_at`),
in plain language and their timezone. If you paused, resumed or deleted a task, say so explicitly.
