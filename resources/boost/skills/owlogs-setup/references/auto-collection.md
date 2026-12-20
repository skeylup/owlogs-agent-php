# What the agent collects on its own

Read the project's `config/owlogs.php` when it is published, otherwise `vendor/skeylup/owlogs-agent-php/config/owlogs.php`, and the `OWLOGS_*` lines of `.env`: they win over the defaults below. A toggle changes with its `.env` variable; a list needs the published config (`php artisan vendor:publish --tag=owlogs-agent-config`).

## Context on every line (no toggle needed)

Every line carries `trace_id`, `span_id` and `parent_span_id` (one trace from the request through its events, jobs and commands), `origin` (`http`, `queue`, `cli`), the app's name, env and URL, the git SHA, and for HTTP the method, URI, route, IP, user agent, `user_id` and the request input (secrets masked). Jobs add their class, attempt, queue and connection; commands their name and arguments. The `fields` and `queue.fields` sections of the config turn each one off: `fields.request_input`, `fields.ip` and `fields.user_agent` are the ones a privacy review may question.

Each request, job, command and scheduled task is timed, and `Measure` spans travel with it ([measures.md](measures.md)).

## Automatic lines: `auto_log.*`

| Key | `.env` | Default | Writes | Notes |
|---|---|---|---|---|
| `route_matched` | `OWLOGS_AUTO_ROUTE_MATCHED` | on | `route.matched: GET path → Controller` (debug) | The first line of an HTTP trace. |
| `job_dispatched` | `OWLOGS_AUTO_JOB_DISPATCHED` | on | `job.dispatched: Class` (info) | Links the job to the trace that queued it. |
| `job_started` | `OWLOGS_AUTO_JOB_STARTED` | on | `job.started: Class` (info) | |
| `job_completed` | `OWLOGS_AUTO_JOB_COMPLETED` | on | `job.completed: Class` (info) | |
| `job_failed` | `OWLOGS_AUTO_JOB_FAILED` | on | `job.failed: Class — message` (error), `job.exception: Class — message` | With the exception. `job.exception` is a warning while the job will be retried, an error once it is final or on the sync queue. |
| `job_retrying` | `OWLOGS_AUTO_JOB_RETRYING` | on | `job.retrying: Class` (warning) | |
| `job_released_after_exception` | `OWLOGS_AUTO_JOB_RELEASED_AFTER_EXCEPTION` | on | `job.released_after_exception: Class` (warning) | Recent Laravel versions only. |
| `job_timed_out` | `OWLOGS_AUTO_JOB_TIMED_OUT` | on | `job.timed_out: Class` (error) | Recent Laravel versions only. |
| `auth_login` | `OWLOGS_AUTO_AUTH_LOGIN` | on | `auth.login: <email>` (info) | The email is in the message. |
| `auth_failed` | `OWLOGS_AUTO_AUTH_FAILED` | on | `auth.failed: <email>` (warning) | The email typed is in the message. |
| `auth_logout` | `OWLOGS_AUTO_AUTH_LOGOUT` | on | `auth.logout: <email>` (info) | |
| `auth_password_reset` | `OWLOGS_AUTO_AUTH_PASSWORD_RESET` | on | `auth.password_reset: <email>` (info) | |
| `auth_verified` | `OWLOGS_AUTO_AUTH_VERIFIED` | on | `auth.email_verified: <email>` (info) | |
| `mail_sent` | `OWLOGS_AUTO_MAIL_SENT` | on | `mail.sending` and `mail.sent: <to> — <subject>` (info) | Recipients and subject are in the message. |
| `notification_sent` | `OWLOGS_AUTO_NOTIFICATION_SENT` | on | `notification.sent: Class via channel` (info) | |
| `notification_failed` | `OWLOGS_AUTO_NOTIFICATION_FAILED` | on | `notification.failed: Class via channel` (error) | |
| `slow_query` | `OWLOGS_AUTO_SLOW_QUERY` | on | `db.slow_query: <ms>ms — <sql>` (warning) | Above `slow_query_ms`. |
| `slow_query_ms` | `OWLOGS_AUTO_SLOW_QUERY_MS` | 500 | | Lower it for a fast app, raise it for reports. |
| `migration` | `OWLOGS_AUTO_MIGRATION` | off | `db.migration: Class (up)` (info) | Noisy on deploys. |
| `db_transaction` | `OWLOGS_AUTO_DB_TRANSACTION` | off | `db.transaction.committed` (debug), `db.transaction.rolled_back` (notice) | Very noisy; only to chase silent rollbacks. |
| `cache_miss` | `OWLOGS_AUTO_CACHE_MISS` | off | `cache.miss: <key>` (debug) | Very noisy. |
| `cache_hit` | `OWLOGS_AUTO_CACHE_HIT` | off | `cache.hit: <key>` (debug) | Very noisy. |
| `http_client` | `OWLOGS_AUTO_HTTP_CLIENT` | on | `http.error: <status> <method> <url>`, `http.connection_failed: <METHOD> <url> — <cause>` | `http.error` is a warning for 429 and 5xx, an error for other 4xx; `http.connection_failed` is a warning. Laravel's `Http` facade only, failures only, with up to 500 characters of the response body. SDKs on their own Guzzle client are not seen. |
| `http_response` | `OWLOGS_AUTO_HTTP_RESPONSE` | on | `http.response: <status> <METHOD> <path>` when the app answered at least `http_response_min_status` | Level from the status. |
| `http_response_min_status` | `OWLOGS_AUTO_HTTP_RESPONSE_MIN_STATUS` | 400 | | 300 adds redirects. |
| `middleware_rejection` | `OWLOGS_AUTO_MIDDLEWARE_REJECTION` | on | `http.rejected: <status> <METHOD> <path> — Exception` for 401, 403, 419 and `abort()` | Laravel does not report these. |
| `validation_failed` | `OWLOGS_AUTO_VALIDATION_FAILED` | on | `validation.failed: <METHOD> <path>` (warning) with the failing fields | Livewire validation too. |
| `validation_messages` | `OWLOGS_AUTO_VALIDATION_MESSAGES` | on | | Adds up to 2 redacted messages per field; off sends the field names only. |
| `schedule` | `OWLOGS_AUTO_SCHEDULE` | off | `schedule.failed: <command> — message` (error) | Failures only: cheap, turn it on when the app has a schedule. |
| `livewire_call` | `OWLOGS_AUTO_LIVEWIRE_CALL` | on | `livewire.call: Component::method` (debug) | The calls also go in the request's context without it. |
| `graphql_operation` | `OWLOGS_AUTO_GRAPHQL_OPERATION` | on | `graphql.operation: <type> <name>` (debug) | Lighthouse only. |
| `model_changes` | `OWLOGS_AUTO_MODEL_CHANGES` | on | `model.created` and `model.updated [fields]` (debug, with redacted attributes), `model.deleted` (info) | Every model unless `model_changes_models` lists some. |
| `model_changes_models` | (config only) | `null`: every model | | A list of model classes; restrict it to the domain models of the workflows. |
| `event_dispatch` | `OWLOGS_AUTO_EVENT_DISPATCH` | on | `event.dispatched: Class` (info) with the event's public scalars and model ids | Application events only: framework and common packages are skipped. |

## Other settings worth knowing

- `ignored_uris`: request paths (`Str::is` wildcards) whose lines are never sent. `broadcasting/auth` is in it by default (`OWLOGS_IGNORE_BROADCASTING`).
- `ignored_events`: event classes (wildcards) left out of `event.dispatched`.
- `ignored_jobs`: class prefixes whose job lines are not sent; the agent's own jobs and the framework's are already left out.
- `redaction.builtin`, `redaction.key_patterns`, `redaction.values`, `redaction.value_regexes`, `redaction.mask`: see [noise-and-privacy.md](noise-and-privacy.md).
- `sampling.levels` (`OWLOGS_SAMPLE_<LEVEL>`) and `sampling.traces` (`'api/polling/*' => 0.05`): a kept trace keeps all its lines, a dropped one disappears whole.
- `dedup`: repeated identical lines within a flush are merged with a count; warnings and above are capped per minute (`OWLOGS_DEDUP_*`). Leave it on.
- `measure.db_queries` (`OWLOGS_MEASURE_DB`), `measure.n_plus_one_threshold`, `measure.memory`: see [measures.md](measures.md).
- `octane.memory_tracking`: `[octane.req.leak_signal]` warnings under Octane, no-op otherwise.
- `livewire.enabled`, `graphql.enabled`, `graphql.ignore_introspection`: the integrations, on when the package is installed.
- `uri_resolver`: a callback to rename the URI of special requests (custom SPA routes) so the traces group by feature.
- `transport.*`, `circuit.*`: shipping (queue, buffer store, limits); not part of this setup unless `owlogs:doctor` complains.
