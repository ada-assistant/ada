# Operations

What to look at to know that Ada works, and where its logs are.

## Is it running?

`ada:status` answers for the whole instance: the checks, every worker and listener with the age of its last heartbeat,
the depth of each queue, the failed messages by class, the last run of each recurring job. It exits with 1 when
something is wrong, so it can also be a scheduled check.

```bash
docker compose exec php php bin/console ada:status          # for a person
docker compose exec php php bin/console ada:status --json   # for a script
```

It never prints the content of a message: only counts and the class of the failed ones.

### Health endpoints

Three public endpoints answer for a container healthcheck or a monitor. They tell *whether*, never *why*: the answer
is `200 {"status":"ok"}`, or `503` when something is wrong. The detail is in `ada:status`. Each answer is kept five
seconds.

| Endpoint | Meaning |
|---|---|
| `GET /api/health/live` | The application answers. Nothing else is asked. |
| `GET /api/health/ready` | This instance can serve: the database answers, every migration is applied, the queue table exists. This is the healthcheck of the `php` service. |
| `GET /api/health` | Everything runs: `ready`, plus a live worker for every queue (`chat`, `background`, `scheduler_tasks`, `scheduler_memory`, and `channels` when messaging apps are set up), a live listener for every messaging app that keeps a connection open, no chat message or terminal turn waiting for more than 5 minutes, and the scheduled tasks looked at within the last 5 minutes. Point your monitor at this one. |

The workers have their own healthcheck in `compose.yaml`: each one writes a heartbeat to the database every 20 seconds,
and `ada:health:worker` fails when a worker or listener of the container has stopped writing it for 90 seconds. A
worker busy in one long job (a memory maintenance lasts minutes) is alive for as long as a job may last, 20 minutes.
Docker does not restart an unhealthy container by itself: `docker compose ps` shows it, and so does `ada:status`.

A worker that is killed (not stopped by its time or memory limit) is noticed within 90 seconds.

### Who runs what

| Service | Queue | What it runs |
|---|---|---|
| `worker-chat` | `chat` | The turns of the web chat, of the messaging apps and of the scheduled tasks, two at a time. |
| `worker-cli` | `chat_cli` | The turns of the terminals (`ada`), two at a time. They last minutes (reading, editing, running commands): on a queue of their own they never keep everybody else waiting. |
| `worker-scheduler` | `background` and the schedules | Titles, e-mails, memory, the clock of the scheduled tasks. |
| `worker-channels` | `channels` | What messaging apps say and what Ada answers there. |

A terminal turn goes to `chat_cli` only while a `worker-cli` is alive; otherwise it waits in `chat` with the
others. An installation that does not run `worker-cli` (a compose file from before it existed) therefore keeps
working, with terminal turns sharing the two places of `worker-chat`. To run more terminal turns at once, raise
`--concurrency` on the `worker-cli` command.

## Logs

In production every container writes **one JSON line per record on stderr**, which is what
`docker compose logs` shows:

```bash
docker compose logs -f php worker-chat
docker compose logs --no-log-prefix php | jq -c 'select(.level >= 400)'
```

Each line carries `message`, `level_name`, `channel`, `context` and, in `extra`, the release (`ada_version`) and, when
a turn is running, the `conversation_id` and `owner_id`. Messages, tool arguments and the addresses of feeds, calendars
and connectors are never logged.

`ADA_LOG_LEVEL` sets the lowest level kept (`debug`, `info`, `notice`, `warning`, `error`; default `info`). `info`
is what lets you follow a turn; `warning` is quieter on a large instance.

Docker rotates the files of its `json-file` driver; `compose.yaml` keeps five of 50 MB per container. To send the logs
elsewhere, set another [logging driver](https://docs.docker.com/engine/logging/configure/) on the `x-ada` anchor.

## The Status page

**Administration → Status** shows in the browser what `ada:status` prints: the checks, the workers and listeners, the
queues, the recurring jobs, and the failed messages one by one.

## Diagnostics

**Administration → Diagnostics** says what is missing from the installation before the day it is needed: no mail
transport, no VAPID keys, secrets encrypted with `APP_SECRET`, an unpinned version, no web search, no Sentry. It also
tries, on demand, an e-mail to your own address (sent at once, not through the queue), a push notification to your
browsers and a short completion from any text model (not metered). The answer is a verdict and the class of the error;
the detail is in the logs of `php`. A provider is tried from **Administration → Providers**.

## Failed messages

A message that fails is kept in the `failed` queue for 30 days. A count that grows is the sign to look at the logs of
the worker that handled them. On the Status page, each one shows its kind, when and how it failed, and never its
content. Deleting one, or sending it again, asks for a recent sign-in and is written to the audit journal.

Only maintenance messages and e-mails can be sent again. A chat turn or a scheduled run can only be deleted: it would
answer hours later, in a conversation that moved on, on the quota of its owner, who has "Retry" or "Run now" for that.
The owner of a conversation whose turn failed this way finds an error line in it.

From the console, `messenger:failed:show` prints a message whole, its content included:

```bash
docker compose exec php php bin/console messenger:failed:show
```

## The web server

The web server also exposes its own metrics on `localhost:2019/metrics`, inside the `php` container only. They are not
published: read them with `docker compose exec php curl -s localhost:2019/metrics`.
