# Changelog

All notable changes to `skeylup/owlogs-agent-php` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Redaction v2, on by default and shared with the Go and Rust agents: a built-in list of key names hides secrets, payment data (cards, Cashier, Stripe: `pm_type`, `pm_last_four`, `stripe_id`, `payment_method`, `billing_details`, `receipt_email`, `Stripe-Signature`...), one-time codes and 2FA (`otp`, `pin`, recovery codes...), bank data (`iban`, `bic`, account numbers) and identity numbers (`ssn`, `nir`, `passport`...). Keys are split into words, so `cardNumber`, `card_number` and `X-Card-Number` match alike and `pin` no longer hides `shipping`.
- `redaction.values` (`OWLOGS_REDACT_VALUES`, default `true`): card numbers (Luhn), IBANs and JWTs found in any string value are masked. `redaction.builtin` (`OWLOGS_REDACT_BUILTIN`, default `true`) turns the built-in list off.
- The sensitive parameters of the uri query string and the public properties of a command or job are masked too.
- Server-managed interception rules: the drop / mask / partial rules of the workspace (JSON paths in the columns, URL query parameters, `ip`, `user_id`, `user_agent`) are fetched in the background by the ship job and applied to every row before it is sent, so the value never leaves your server. One fetch every 10 minutes per application, shared through the cache store (`owlogs:rules`, `owlogs:rules:lock`); a failed fetch keeps the last good rules and never affects logging. `hash` rules stay on the server (the agent holds no key). The rules URL is the ingest URL with `/ingest` replaced by `/rules` (`OWLOGS_RULES_URL` overrides it); `OWLOGS_RULES=false` turns the feature off.

### Changed

- `redaction.key_patterns` now holds your extra patterns, added to the built-in list, and is empty by default. A published config that still lists the former eight defaults keeps working, they are redundant. Patterns are matched against the key with its separators removed (`credit_card` matches `creditCardNumber`). Because custom patterns are compared without separators, a short pattern such as `auth_` now matches `author`: keep custom patterns specific, they may hide more than before.
- Keys holding non-ASCII characters are split like the Rust agent (Unicode letters and digits are word characters, anything else separates), and the detectors run on long strings through PCRE.

- `job.exception` is a WARNING while the job will be retried and an ERROR once it is final (failed, deleted, or run on the sync queue). `http.error` is a WARNING for 429 and 5xx, `http.connection_failed` is always a WARNING. **If you alert on level ERROR, you no longer get these lines**: alert on `job.failed` (still an ERROR) or on the WARNING lines instead. While the circuit breaker is open (Owlogs unreachable), only rows from `transport.circuit.retain_min_level` up are kept (`error` by default): set `OWLOGS_CIRCUIT_RETAIN_MIN_LEVEL=warning` to keep these lines too.
- `http.connection_failed` carries its cause: `http.connection_failed: GET <url> — <cause>`, and `context.error` (cURL trailer cut, 200 characters). The message prefix is unchanged. No cause on Laravel versions whose `ConnectionFailed` event has no exception.
- The `user:password@` of an outgoing url is no longer logged by `http.error` and `http.connection_failed`.
- The urls found in a cause, in `job.failed` and in `job.exception` messages keep their scheme, host and path only: credentials, query string and fragment are dropped (`Redactor::redactUrlsIn`).

### Fixed

- `user_id` is filled from the user logged in when the record is written when the context does not hold it (an auth guard that runs after `AddLogContext`, as with GraphQL or Sanctum). Before, those rows carried the user in `extra.user` only and the viewer showed them as guests. The guard is still looked up at most once per record, and not at all when the context already holds the user's id and details.

## [1.2.0] - 2026-12-16

### Added

- Every queued job records a `job` measure (`meta.job` is its class) and carries `duration_ms`, like requests, commands and scheduled tasks.
- A unit of work (request, command, scheduled task, job) whose rows have all been sent already, or that logged nothing, sends one `owlogs.measures` row (INFO) when you recorded measures with `Measure`. Without any of yours, nothing is sent.

### Changed

- Successful requests, commands, scheduled tasks and jobs now carry `duration_ms` and their full `measures` list, on the last row they logged. No row is added for it.
- A sync job, an `Artisan::call()` or a scheduled task run inside another unit records into that unit's measures and no longer flushes on its own: only the outermost unit does. Inside a command, which may run for days, the end of a nested unit still flushes once the oldest buffered row is 2 s old or `batch_size` rows are waiting.
- The `measures` field of a row is capped at 30000 bytes (the server drops it as a whole above 32768): the unit's own measure is kept, then the earliest ones that fit.
- A job dispatched from outside any trace now gets its own `trace_id`.
- A failed job now flushes when it ends, not at the next successful one.

### Fixed

- `Measure` spans and the `request` / `command` / `scheduled_task` measure recorded after the last log line were never sent: on a successful execution, usually all of them.
- A sync job or an `Artisan::call()` dropped the measures the caller had recorded.
- The `job.completed` row was written after the job's flush, so it waited for the next one.
- For a scheduled task that throws, `schedule.failed` was logged after the task's context had been cleared. A task that only returns a non-zero exit code still logs it without that context: Laravel reports the task finished first.
- A queued job no longer inherits the `duration_ms` of its dispatcher.

### Known limits

- Rows already flushed before the unit ends (buffer ceiling, Octane window) keep the measures they had when logged. If the unit has no row left and you recorded no measure, its duration is not sent.
- The `owlogs.measures` row goes through the `owlogs` channel: a `LOG_LEVEL` above `info`, sampling or an open circuit drops it. Spans named `request`, `command`, `scheduled_task`, `job`, `db` or `n+1` are taken for the agent's own and do not trigger it.
- Measures recorded after the response is built (terminable middleware, `terminating` callbacks, `dispatchAfterResponse`) are only sent if something logs afterwards.
- A job killed by its timeout, and a command that throws on a Laravel version that does not fire `CommandFinished` then, are not amended.
- In a long-running command that runs many sync jobs or nested commands, their measures add up in memory until the command ends; once past the cap, later ones are not sent. Its rows ship at the end of a nested unit only: one that runs none waits for its end or the buffer ceiling.

## [1.1.0] - 2026-12-16

### Added

- Laravel 8 to 10: the context now travels with queued jobs (in their payload), so a job stays in the trace of what dispatched it.
- Auto-log: form validation failures (HTTP and Livewire) are logged as `validation.failed: <METHOD> <path>` (WARNING) with the failing field names, redacted messages and counters, and are never collapsed by dedup. Flags `auto_log.validation_failed` (false restores `http.rejected`) and `auto_log.validation_messages`, both `true` by default.
- Auto-log: `job.released_after_exception` (WARNING) and `job.timed_out` (ERROR) on Laravel versions that ship these events (`auto_log.job_released_after_exception`, `auto_log.job_timed_out`).
- Octane: a request whose worker memory grows by more than `octane.leak_signal_threshold_mb` (5 MB) logs `[octane.req.leak_signal]` with `delta_mb`, for the memory tool's `kind=leaks`. `OWLOGS_OCTANE_MEMORY_TRACKING=false` turns it off.
- Transport: every batch carries an `X-Owlogs-Batch-Id` (a hash of its rows), so a batch sent again after a timeout is not stored twice.
- Transport: a chunk refused with `413 Payload Too Large` is sent again in two halves (down to a single row) instead of being dropped.
- Transport: `Retry-After` (seconds or HTTP date) is honoured on `429` (the circuit re-arms after it, never later than `circuit.cooldown_s`) and on `5xx` retries (capped at 600 s); without it the existing backoff applies.
- Transport: rows the server accepted the batch without (`rejected` in the `202` body) are reported once in the local `single` log.

### Changed

- The package is now `skeylup/owlogs-agent-php` and replaces `skeylup/owlogs-agent`: `composer remove skeylup/owlogs-agent && composer require skeylup/owlogs-agent-php`. Namespace, config and `OWLOGS_*` variables are unchanged.
- Transport: on `429`, the circuit reason is the server's `error` code when it sends one (e.g. `volume_rate_limit`), `quota_exhausted` otherwise.
- Boost skills: the `owlogs-agent` skill is split into a short `SKILL.md` and `references/` files (Measure, HasLogContext, per-layer rules), and no longer assumes the host app uses a given tenancy package or auth stack.

### Removed

- The `transport.min_flush_interval_ms` and `breadcrumbs.enabled` config keys: neither was read (`ship.debounce_ms` paces shipping; `Breadcrumb` is a no-op).

### Fixed

- `queue:retry` stopped with `Call to undefined method stdClass::resolveName()` when `auto_log.job_retrying` was on (its default): the retry event carries the `failed_jobs` row, not a job. The job is now put back on its queue and `job.retrying` names its real class (`data.commandName`), with its `uuid`.
- An auto-log listener that throws no longer breaks the code that fired the event: the failure goes to PHP's error log.
- After a sync job (`dispatch_sync`, `sync` or `deferred` connection), the rest of the request was logged as that job (its `span_id`, `origin=queue`, `job_class`).
- After `Artisan::call()` inside a request or a job, the rest of it was logged with `origin=cli`.
- A process running several commands gave them all the same `trace_id`.
- Identical rows of two executions (two jobs, two requests) are no longer merged into one.
- The agent no longer crashes the application on: invalid UTF-8 or NAN in a log context, encrypted jobs (`ShouldBeEncrypted`), jobs with an uninitialized typed property, `queue:retry`, mail on Laravel 8, cache logging (endless loop on its own keys, events without `storeName`), an `AuthorizationException` on Laravel 8.
- Rows and batches with invalid UTF-8 are no longer dropped.
- A 429 with the circuit breaker disabled no longer re-dispatches the ship job in a loop.
- Tables such as `blog_entries` or columns such as `jpg_url` are no longer treated as internal.
- PostgreSQL and SQLite queries on different tables are no longer merged into one false N+1.
- A job without properties no longer inherits the `job_props` of its dispatcher or of the previous job.
- PHP 8.1: `BuffersAndShips` declared constants in a trait (PHP 8.2+), which is a fatal error on 8.1. They are now static properties.
- `guzzlehttp/guzzle` is now a requirement: the agent uses Laravel's HTTP client, which Laravel 10 only suggests it for.
- Livewire 3 (3.0 to at least 3.7) calls component hooks with three arguments: `OwlogsLivewireHook::call()` required five and threw an `ArgumentCountError` on every Livewire method call. The last two are now optional.
- The shutdown flush can no longer raise a fatal error when the container is already gone.

## [1.0.25] - 2026-11-24

### Fixed

- Truncate `caller_file` (512), `caller_method` (255) and `route_name` (255) to the API limits so one oversized value no longer gets the whole batch rejected (422).

## [1.0.24] - 2026-09-29

### Fixed
- **`notification.failed` auto-log fataled on channels that report a non-array payload.** `NotificationFailed::$data` is channel-defined and untyped; the listener read it as `$event->data['message'] ?? ...`, so a channel passing a value object (e.g. `NotificationChannels\Expo\ExpoError`), an exception, or a string killed the listener with `Error: Cannot use object of type ... as array` — and, because listeners run inside `SendQueuedNotifications`, failed the queued notification job that was merely reporting a delivery failure. The payload is now unwrapped defensively (Throwable, `Arrayable`, `JsonSerializable`, plain object, string, array); when no usable message can be read, `error` is logged as `null` instead of a made-up value.
- `notification.sent` / `notification.failed` no longer assume the notifiable is an Eloquent model: on-demand notifications (`Notification::route()`) pass an `AnonymousNotifiable`, which has no `getKey()`. `notifiable_id` is now `null` for those instead of throwing.

## [1.0.23] - 2026-07-06

### Fixed
- **Silent buffered-log loss under ship-queue lag.** `transport.buffer.max_age_s` now defaults to `0` (disabled) instead of `60`. The old default was a drain-time guillotine measured from `logged_at`, but the nominal store→ship latency (`ship.debounce_ms` + queue wait + up to the 120s retry backoff) routinely exceeds 60s, so every drain silently discarded the oldest — usually the majority — of the batch whenever the ship queue fell even slightly behind. Storage is still bounded by the FIFO `max_rows` cap; a genuine post-outage backlog is still bounded by `retry_max_age_s` (recovery window only). Set `OWLOGS_BUFFER_MAX_AGE_S` explicitly only if you want a hard nominal cutoff sized above your worst-case ship latency.
- **`ShipBufferedLogsJob` lost the in-flight batch on transient failure.** Rows are drained into a local array and the job carries no payload, yet on a 5xx / timeout / network error the job was released for a retry without putting them back — so the retry re-drained only fresh rows and the failed batch was lost (contradicting the "at-least-once" docblock). The unsent chunks (failing + not-yet-attempted) are now appended back onto the store before release, so the retry reships them (bounded by the FIFO `max_rows` cap).
- Telescope's `ProcessPendingUpdates` (and any `Laravel\Telescope\` job) is now treated as an internal job and never auto-logged. It was dispatched during the agent's own `ShipBufferedLogsJob` terminating phase — after `handle()`'s suppression window had closed — which tagged that span with `job_class=ShipBufferedLogsJob` and mislabelled the whole parent trace (e.g. a scheduled `artisan` command appeared as `ShipBufferedLogsJob`). Apps running Telescope alongside the agent now keep correctly-titled traces.

### Added
- `owlogs.ignored_jobs` config — class-name prefixes whose job lifecycle auto-logs are dropped, extending the built-in internal-job set (`Skeylup\OwlogsAgent\`, `Illuminate\Queue\`, `Laravel\Telescope\`, ...) for third-party infrastructure jobs without patching the package.
- Laravel **8.65 → 13** support, PHP **8.1+**. Monolog 2/3 compatibility via two `RemoteHandler` variants picked at boot by `RemoteLogChannel`. Cross-version `Context` API wrapped in `Compat\ContextShim` (delegates to Laravel 11+ Context, falls back to a per-process polyfill on L8/L9/L10).
- `ContextShim` polyfill for older Laravel — same `addHidden / pushHidden / getHidden / allHidden / hydrated` surface, in-process store when Laravel's native facade is missing.
- `IdShim::ulid()` — `Str::ulid()` on L9+, falls back to `Str::random(26)` on L8.
- `owlogs:install` artisan command — guided installer: validates the workspace API key against the ingest endpoint, writes/updates the `OWLOGS_*` block in `.env` diff-aware, auto-detects the buffer store (redis when reachable, file otherwise), optionally emits test logs and finishes by running `owlogs:doctor`.
- `owlogs:doctor` artisan command — diagnoses every link of the shipping chain in one pass (API key, ingest endpoint, buffer store, cache debounce, queue connection, worker probe, ingest circuit, pending backlog). Exits non-zero only on failed checks, safe to wire into CI. `--reset-circuit` closes a tripped ingest circuit.
- `owlogs.redaction` config — central PII scrubbing for everything the agent captures (request input, log context/extra, Livewire call params, model-change attributes): `key_patterns` (case-insensitive key substrings, whole value masked) and `value_regexes` (PCRE applied to every captured string value), replacing the lists previously hardcoded in `AddLogContext`, `AutoLogger` and `OwlogsLivewireHook`.
- `owlogs.sampling` config — volume dials enforced before buffering: per-level keep probabilities (`OWLOGS_SAMPLE_*`) and per-URI-pattern trace sampling derived deterministically from the `trace_id` (a kept trace keeps all its rows, a dropped trace disappears entirely).
- `owlogs:emit-test-logs` artisan command — emits one log of every captured kind, tagged with a shared `test_run_id`, for sandbox / smoke-test scripts.
- Three new auto-log sources: `OWLOGS_AUTO_ROUTE_MATCHED` (on by default), `OWLOGS_AUTO_DB_TRANSACTION` (off), `OWLOGS_AUTO_LIVEWIRE_CALL` (off).

### Changed
- **Breadcrumb feature retired.** `Skeylup\OwlogsAgent\Breadcrumb` keeps its public API (`add / all / clear`) but every method is now a **no-op** — existing call sites compile without throwing. Auto-log lines tagged with the shared `trace_id` produce the same chronological narrative without the per-record payload duplication, and they cost less quota (one row per event vs. N decorations attached to every downstream row in the trace). Migration is best done call-site by call-site; until then existing `Breadcrumb::add()` lines silently no-op.

### Removed
- `breadcrumbs` is no longer populated on outgoing log rows (DB column is preserved for backwards-compat with the server schema). Server-side AI markdown export, MCP tool descriptions, embedding builders, and the workspace trace-detail UI no longer reference breadcrumbs.

## [1.0.9] - 2026-04-21

### Changed
- `RemoteHandler::buildRow()` no longer falls back to `auth()->id()` per log record. Resolving the guard + user provider on every record accumulated to dozens of redundant resolutions on busy requests. `user_id` is already populated once per request/job by `AddLogContext`, the `CommandStarting` listener, or the queue `Context::hydrated` listener — `buildRow` now reads it from context or emits `null`.

## [1.0.3] - 2026-04-19

### Fixed
- CLI (`CommandStarting`) context now populates `app_name`, `app_env`, `app_url`, `git_sha`, and (when authenticated) `user_id`, mirroring the HTTP middleware. Log rows emitted from artisan commands — and queue jobs chained from them — were previously missing the app identity, which broke per-environment filtering in the viewer.
- Queue `Context::hydrated` listener now defensively fills `app_name`, `app_env`, `app_url`, `git_sha` when absent from the dispatcher-serialized context (covers jobs dispatched from tinker, bare CLI, or external processes).

### Added
- `CommandFinished` listener that records `duration_ms` and a `command` measure, matching the per-request timing captured by `AddLogContext`.
- `AddLogContext::resolveGitSha()` is now a public static helper so the CLI + queue listeners can reuse the cached SHA resolution.

## [1.0.2] - 2026-04-19

### Fixed
- `RemoteHandler` now normalises `logged_at` to UTC before shipping. Apps running in a non-UTC timezone were sending local timestamps, which the server stored verbatim as `timestamp WITHOUT time zone` — the logs ended up offset by the TZ delta and fell outside the UI's default time window.

## [1.0.0] - 2026-04-19

### Added
- Initial public release.
- Automatic log context enrichment (`trace_id`, `span_id`, `origin`, user / tenant / route / timing).
- HTTP middleware, queue `Queue::before/after`, and `CommandStarting` listeners to propagate context across runtimes.
- `RemoteHandler` + `SendLogsJob` for async, buffered shipping to the Owlogs ingest endpoint.
- `Measure` helper and opt-in DB query tracking with N+1 detection.
- `Breadcrumb` helper and `HasLogContext` contract for model enrichment.
- Opt-in auto-logging for auth, job lifecycle, mail, cache, slow queries, migrations, scheduled tasks and model changes.
- Octane-safe flushing via a 1s tick plus shutdown / `Queue::after` fallbacks.
