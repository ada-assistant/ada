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
| `GET /api/health` | Everything runs: `ready`, plus a live worker for every queue (`chat`, `background`, `scheduler_tasks`, `scheduler_memory`, and `channels` when messaging apps are set up), a live listener for every messaging app that keeps a connection open, no chat message waiting for more than 5 minutes, and the scheduled tasks looked at within the last 5 minutes. Point your monitor at this one. |

The workers have their own healthcheck in `compose.yaml`: each one writes a heartbeat to the database every 20 seconds,
and `ada:health:worker` fails when a worker or listener of the container has stopped writing it for 90 seconds. A
worker busy in one long job (a memory maintenance lasts minutes) is alive for as long as a job may last, 20 minutes.
Docker does not restart an unhealthy container by itself: `docker compose ps` shows it, and so does `ada:status`.

A worker that is killed (not stopped by its time or memory limit) is noticed within 90 seconds.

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

## Failed messages

A message that fails is kept in the `failed` queue. `ada:status` counts them by class: a count that grows is the sign
to look at the logs of the worker that handled them. To inspect or replay one by hand:

```bash
docker compose exec php php bin/console messenger:failed:show
docker compose exec php php bin/console messenger:failed:retry --redispatch
```

Do not replay `UserMessage` (a chat turn, which would answer hours later, in a conversation that moved on, on the
quota of its owner): the user can use "Retry" in the conversation.

## The web server

The web server also exposes its own metrics on `localhost:2019/metrics`, inside the `php` container only. They are not
published: read them with `docker compose exec php curl -s localhost:2019/metrics`.
