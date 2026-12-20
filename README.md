# Owlogs Agent

Ship Laravel logs — with rich context, tracing IDs, caller location, queue job metadata, and sanitized request body — asynchronously to [**Owlogs**](https://www.owlogs.com).

Drop-in, zero-config, Octane-safe. Works with Laravel 8.65 through 13.

---

## Requirements

- **PHP 8.1+** and **Laravel 8.65+**.
- Laravel 8 to 10 have no `Context`: the agent keeps its own and carries it in the job payload, so a request and its jobs stay one trace there too.
- A queue driver (redis, database, sqs, etc.) — **required**: the ship job runs on the queue, no HTTP call blocks a request.
- A persistent cache store (redis, file, database, memcached) — the debounce marker uses `Cache::add`; the `array` driver prevents de-duplication across requests.
- Redis **or** a writable filesystem — for the cross-process log buffer store (see *How it works*).
- An **Owlogs account** (free sign-up at [owlogs.com](https://www.owlogs.com)) to get a workspace API key.

### Tested Laravel × PHP matrix

| Laravel | PHP   | Monolog |
|---------|-------|---------|
| 8.65+   | 8.1   | 2.x     |
| 9.x     | 8.1   | 2.x     |
| 10.x    | 8.1+  | 3.x     |
| 11.x    | 8.2+  | 3.x     |
| 12.x    | 8.2+  | 3.x     |
| 13.x    | 8.3+  | 3.x     |

> **EOL notice** — Laravel 8 and 9 are upstream EOL (no more security
> patches). The agent runs on them today; we cannot promise to chase Laravel
> regressions there.

---

## Features

- **Automatic context enrichment** on every log entry: `trace_id`, `span_id`, `origin`, `user_id`, `app_name`, `app_env`, `app_url`, `git_sha`, `uri`, `route_name`, `route_action`, `ip`, `user_agent`, `duration_ms`, etc.
- **Distributed tracing**: the same `trace_id` flows from an HTTP request into every queue job it dispatches, so you can reconstruct the full lifetime of a request. Sync jobs, nested jobs and retries are part of it: each execution has its own `span_id` and names its dispatcher in `parent_span_id`. This holds on every supported Laravel version.
- **Caller location**: each log entry carries the `file:line` and `Class@method` where `Log::*()` was actually called — not the framework frame.
- **Queue job metadata**: job class, attempt, queue, connection, plus the public (scalar) properties of the job payload.
- **Artisan command metadata**: command name and arguments for CLI origin logs.
- **Sanitized request input**: POST / PUT / PATCH bodies are captured with secrets, payment (card, Cashier, Stripe), one-time-code, bank and identity values redacted by default, and card numbers, IBANs and JWTs hidden in free text (see [Security](#security)).
- **Exception stacktraces** including up to 3 levels of chained exceptions.
- **Performance spans** via the `Measure` helper and optional automatic DB query tracking with N+1 detection.
- **Lifecycle auto-logging** (most of it on by default, each part toggled with an `OWLOGS_AUTO_*` variable) for route matched, auth events, job lifecycle, mail, cache, slow queries, scheduled tasks, model changes, DB transactions, Livewire calls, GraphQL operations, and more. Replaces the old breadcrumb pattern: each captured event becomes a standalone log line tagged with the shared `trace_id` — the timeline correlates the same way without the per-row payload overhead.
- **Async delivery** via a debounced queue job: N flushes (HTTP request + queue jobs it dispatches) in the same window collapse to a single `ShipBufferedLogsJob` — no cascade, no blocking.
- **Runtime-aware buffering**: non-Octane accumulates in RAM and flushes once per request/job/command boundary; Octane batches across requests with a 2 s / 20-log window so workers ship fewer, bigger payloads.
- **Octane-safe**: no container / request injection into singletons, all state is reset between requests.

---

## Quickstart

```bash
composer require skeylup/owlogs-agent-php
php artisan owlogs:install --key=owl_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

Coming from `skeylup/owlogs-agent`: `composer remove skeylup/owlogs-agent && composer require skeylup/owlogs-agent-php`. Namespace, config and `OWLOGS_*` variables are unchanged.

That's the recommended path. The installer validates the key against the ingest endpoint (a bad key aborts before anything is written), writes the `OWLOGS_*` block to `.env` (diff-aware — existing lines are updated in place, package defaults are never added), auto-detects the buffer store (`redis` when reachable, `file` otherwise) and finishes by running `php artisan owlogs:doctor`. Useful flags: `--ingest-url=`, `--buffer-store=redis|file`, `--queue=`, `--env-file=`, `--no-validate`, `--emit-test-logs`, `--skip-doctor`. Grab the key from your workspace's **API keys** page on [owlogs.com](https://www.owlogs.com).

**Manual alternative** — add the key to `.env` yourself:

```env
OWLOGS_API_KEY=owl_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

That's it. With `LOG_CHANNEL=stack` (Laravel's default), any `Log::info(...)`, `Log::error(...)`, etc. is now shipped to Owlogs asynchronously via a queue job — the agent registers the `owlogs` channel on boot and appends it to your `stack` channel for you. No edits to `config/logging.php` or `LOG_STACK` required.

Prefer remote-only shipping? Set `LOG_CHANNEL=owlogs`.

If `OWLOGS_API_KEY` is empty, the queue job is still dispatched but returns silently without hitting the network — handy for local development.

### Skills for your AI tool (Laravel Boost)

The package ships three skills that [Laravel Boost](https://github.com/laravel/boost) copies into the folder your AI tool reads (Claude Code, Cursor, Copilot, Codex…):

| Skill | What it does |
|---|---|
| `owlogs-setup` | A guided setup, one phase at a time, that asks before every change: workflow map, automatic collection, users, noise and privacy, decision logs (each line approved by you), measures, and a check on a real trace. Keeps its decisions in `docs/owlogs.md`. |
| `owlogs-agent` | The rules your AI follows whenever it writes code: only decision logs the agent cannot see on its own. |
| `owlogs-mcp` | How to read your workspace's logs and traces through the Owlogs MCP server. |

```bash
composer require laravel/boost --dev   # if Boost is not installed yet
php artisan boost:install              # first time: pick your AI tools, tick skeylup/owlogs-agent-php
php artisan boost:update               # Boost already installed: tick skeylup/owlogs-agent-php when asked
```

Run `boost:update` from your terminal: when Composer runs it (a `post-update-cmd` script), it refreshes the skills already chosen but does not offer new packages. Then ask your AI tool: *"Use the owlogs-setup skill to set up Owlogs in this project."*

### Customising the config (optional)

Only publish the config file when you actually want to tweak something beyond env vars:

```bash
php artisan vendor:publish --tag=owlogs-agent-config
```

### Opt out of auto-registration

If you'd rather wire things manually (custom stack logic, explicit `LOG_STACK`, or an alternate channel definition), set:

```env
OWLOGS_AUTO_REGISTER_STACK=false
```

Then declare the channel yourself in `config/logging.php`:

```php
'owlogs' => [
    'driver' => 'custom',
    'via'    => \Skeylup\OwlogsAgent\Handlers\RemoteLogChannel::class,
    'level'  => env('LOG_LEVEL', 'debug'),
    'tap'    => [\Skeylup\OwlogsAgent\LogContextTap::class],
],
```

…and add `owlogs` to your `LOG_STACK` (e.g. `LOG_STACK=single,owlogs`).

### Upgrading from an earlier version

Earlier versions required you to declare the `owlogs` channel in `config/logging.php` and list it in `LOG_STACK` by hand. Both are now done at boot. After upgrading you can safely:

- Remove the manual `'owlogs' => [...]` entry from `config/logging.php`.
- Drop `owlogs` from `LOG_STACK` in `.env` (e.g. `LOG_STACK=single`).

Either is also fine to keep — a pre-existing channel definition is never overwritten, and the stack injection skips `owlogs` if it's already present.

---

## How it works

```
┌──────────────┐   ┌───────────────┐   ┌─────────────────┐   ┌─────────────────┐   ┌───────────────────────┐
│  Log::info() │ → │  LogContext   │ → │ RemoteHandler   │ → │ LogBufferStore  │ → │ ShipBufferedLogsJob   │
│              │   │     Tap       │   │ (RAM, policy)   │   │ (Redis / file)  │   │ (queued, debounced)   │
└──────────────┘   └───────────────┘   └─────────────────┘   └─────────────────┘   └──────────┬────────────┘
                                              ▲                      ▲                        │
                                              │                      │                        ▼
                                          flush on                Cache::add          POST /api/owlogs/ingest
                                          boundary                  debounce          X-Api-Key: owl_…
                                       (or Octane                  (once per
                                         window)                 10 s window)
```

The pipeline has two independent stages — a per-process RAM buffer and a cross-process persistent buffer — both with their own bounded-size / bounded-time guarantees. Together they collapse what used to be *one queue job per flush* into *one ship job per debounce window*.

1. **Context enrichment.** Global middleware `AddLogContext` populates Laravel's `Context` facade on every HTTP request with tracing, routing, user and timing fields. The same context flows into queue jobs (`Context::hydrated`) and artisan commands (`CommandStarting`).
2. **Caller trace + formatter.** `LogContextTap` attaches a Monolog processor that resolves the real `file:line` / `Class@method` of the caller (skipping framework frames) and sets a JSON formatter.
3. **RAM buffer, runtime-aware.** `RemoteHandler` accumulates records in memory. When to drain RAM → store is chosen by the active `FlushPolicy`:
    - **`EndOfRequestPolicy`** (non-Octane: PHP-FPM / Herd, artisan one-shot, `queue:work`): no mid-request flush. Drain on `app()->terminating()`, `Queue::after`, `CommandFinished`, plus a `register_shutdown_function` safety net.
    - **`OctaneWindowPolicy`** (Swoole / RoadRunner / FrankenPHP): drain when the RAM buffer reaches `octane.batch_count` (20) **or** `octane.window_ms` (2 000) have elapsed since the first buffered record. Under Swoole, `Octane::tick` enforces the window even during idle periods; RR / FrankenPHP check on each `RequestTerminated` + `WorkerStopping`.
    - Runtime is detected from `$_SERVER['LARAVEL_OCTANE']`. `OWLOGS_FLUSH_STRATEGY=octane|end_of_request` forces one or the other (tests / edge cases).
    - An unconditional hard ceiling at `2 × batch_size` / `2 × max_payload_bytes` forces a flush no matter the policy — protects against a runaway caller looping on `Log::*`.
4. **Cross-process store.** On flush, rows are appended to a `LogBufferStore`:
    - `redis` (default) — single Redis list, atomic Lua-scripted `LRANGE` + `LTRIM` drain. Multiple concurrent processes append safely; a drain always returns distinct rows. Requires `OWLOGS_BUFFER_REDIS_CONNECTION` (default `default`).
    - `file` — JSONL under `OWLOGS_BUFFER_FILE_PATH` (default `storage/app/owlogs/buffer.jsonl`) with advisory `flock(LOCK_EX)`. Zero dependencies beyond a writable filesystem.
    - `memory` — in-process, testing only.
5. **Debounced dispatch.** After appending, `RemoteHandler::flush()` tries to dispatch **one** `ShipBufferedLogsJob` guarded by `Cache::add('owlogs:ship:pending', ttl)`. Any flush fired within the debounce window (`ship.debounce_ms`, default 10 000) sees the marker and appends without dispatching — so an HTTP request that fans out to 15 queue jobs still queues a single ship job.
6. **Ship job.** `ShipBufferedLogsJob::handle()` releases the marker, drains up to `ship.batch_count` (256) rows from the store, splits the payload by `max_payload_bytes` (each split becomes one HTTPS POST, gzipped, to `https://www.owlogs.com/api/owlogs/ingest`), and self-re-dispatches (no delay) while `store.size() > 0`. `RemoteHandler::$suppressed` is held `true` for the duration so nothing the job does can feed back into the buffer.
7. **Retries.** Each POST retries 3 times with backoff `[5, 30, 120]` seconds on 5xx / network errors. 4xx client errors (bad key, invalid payload), `403` (no active subscription) and `429` (quota exhausted) abandon without retry. The rows already drained from the store are serialized into the job payload, so a retry re-ships the same batch (at-least-once, never lost on transient 5xx).

---

## Enriching logs from your models

Implement `HasLogContext` on any Eloquent model to expose safe, curated metadata in logs — instead of dumping the whole model.

```php
use Skeylup\OwlogsAgent\Contracts\HasLogContext;

class User extends Authenticatable implements HasLogContext
{
    public function toLogContext(): array
    {
        return [
            'email' => $this->email,
            'role'  => $this->role,
            'plan'  => $this->subscription?->plan_name,
        ];
    }

    public function getLogContextLabel(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }
}
```

When the authenticated user implements this interface, the data is attached to every log entry under `extra.user` and `extra.user_label`. When passed explicitly as context (`Log::info('...', ['user' => $user])`), the same transformation happens — no more accidental serialization of sensitive fields.

---

## Performance measurement

```php
use Skeylup\OwlogsAgent\Measure;

// Manual span
Measure::start('generate_invoice', ['invoice_id' => 42]);
// ... work ...
Measure::stop('generate_invoice');

// Closure wrapper
$result = Measure::track('stripe.charge', fn () => Stripe::charge($cents));

// Instant checkpoint
Measure::checkpoint('cache.hit', ['key' => 'user:42']);
```

Spans are stored on Laravel's `Context`. Each log entry carries those recorded before it, and when the unit of work ends (request, artisan command, scheduled task, queued job) the last entry it logged gets the full list, so what was measured after your last log line is not lost. No entry is added for it. A `measures` field holds at most 30000 bytes: the unit's own measure is kept, then the earliest ones that fit.

- Each unit records its own measure: `request`, `command` (`meta.command`), `scheduled_task`, `job` (`meta.job`), and sets `duration_ms` on that last entry.
- A sync job, an `Artisan::call()` or a scheduled task run inside another unit records into that unit's measures; only the outermost one amends and flushes. Inside a command, the end of a nested unit also flushes once the oldest buffered entry is 2 s old or `batch_size` entries are waiting.
- If no entry of the unit is left to amend (nothing was logged, or it was already flushed) and you recorded measures, one `owlogs.measures` entry (INFO) carries them. It obeys the channel's log level and sampling.
- Measures recorded after the response is built (terminable middleware, `terminating` callbacks) are only sent if something logs afterwards.

Enable automatic DB query tracking with:

```env
OWLOGS_MEASURE_DB=true
OWLOGS_N_PLUS_ONE_THRESHOLD=5
```

Every query is recorded as a `db` span, and when the same normalized SQL runs more than N times an `n+1` marker is added to the measures array.

---

## Breadcrumbs *(deprecated)*

The `Skeylup\OwlogsAgent\Breadcrumb` helper still ships but every method is a **no-op** — existing call sites keep compiling without throwing. The feature is retired in favour of richer **auto-logs** (see next section): each framework event becomes a standalone log line tagged with the shared `trace_id`. Filter by `trace_id` in the Owlogs UI to get the chronological narrative the old breadcrumb chain used to produce, without the per-record payload duplication and the extra quota cost.

For custom business steps that no framework event captures, emit a regular log line:

```php
Log::info('[checkout.kyc_step_3_passed]', ['user_id' => $user->id]);
```

Same trace correlation, less ceremony.

---

## Auto-logging lifecycle events

Most lifecycle events are captured automatically out of the box. Flip any switch to `false` in `.env` to disable a category.

| Env var | Default | Event |
|---|---|---|
| `OWLOGS_AUTO_ROUTE_MATCHED`   | `true`  | Router resolves the route — first line of every HTTP trace |
| `OWLOGS_AUTO_JOB_DISPATCHED`  | `true`  | A job is queued |
| `OWLOGS_AUTO_JOB_STARTED`     | `true`  | A worker picks up a job |
| `OWLOGS_AUTO_JOB_COMPLETED`   | `true`  | A job completes successfully |
| `OWLOGS_AUTO_JOB_FAILED`      | `true`  | A job fails for good (`job.failed`, ERROR) and each exception of an attempt (`job.exception`: WARNING while the job will be retried, ERROR once it is final or on the sync queue). Urls in the exception message lose their credentials and query string |
| `OWLOGS_AUTO_JOB_RETRYING`    | `true`  | A retry is requested |
| `OWLOGS_AUTO_JOB_RELEASED_AFTER_EXCEPTION` | `true` | A job threw and was released for another attempt (`job.released_after_exception`, WARNING; only on Laravel versions that ship the event) |
| `OWLOGS_AUTO_JOB_TIMED_OUT`   | `true`  | A job exceeded its timeout (`job.timed_out`, ERROR; only on Laravel versions that ship the event) |
| `OWLOGS_AUTO_AUTH_LOGIN`      | `true`  | User logs in (email, IP, UA) |
| `OWLOGS_AUTO_AUTH_FAILED`     | `true`  | Failed login attempt |
| `OWLOGS_AUTO_AUTH_LOGOUT`     | `true`  | User logs out |
| `OWLOGS_AUTO_AUTH_PASSWORD_RESET` | `true` | Password reset completed |
| `OWLOGS_AUTO_AUTH_VERIFIED`   | `true`  | Email verified |
| `OWLOGS_AUTO_MAIL_SENT`       | `true`  | Mail sending / sent |
| `OWLOGS_AUTO_NOTIFICATION_SENT` | `true` | Notification dispatched |
| `OWLOGS_AUTO_NOTIFICATION_FAILED` | `true` | Notification failed |
| `OWLOGS_AUTO_SLOW_QUERY`      | `true`  | Queries slower than the threshold below |
| `OWLOGS_AUTO_SLOW_QUERY_MS`   | `500`   | Slow-query threshold in ms |
| `OWLOGS_AUTO_MIGRATION`       | `false` | Migration ran (opt-in — noisy on deploys) |
| `OWLOGS_AUTO_DB_TRANSACTION`  | `false` | DB transaction committed / rolled back (opt-in — useful to debug silent rollbacks) |
| `OWLOGS_AUTO_CACHE_HIT` / `OWLOGS_AUTO_CACHE_MISS` | `false` | Cache events (opt-in — very high volume) |
| `OWLOGS_AUTO_HTTP_CLIENT`     | `true`  | Outgoing HTTP client errors (>= 4xx). `http.error` is a WARNING for 429 and 5xx (temporary), an ERROR for the other 4xx. `http.connection_failed` is a WARNING with its cause (`http.connection_failed: GET <url> — <cause>`, `context.error`; urls in the cause keep scheme, host and path only; the cause needs a Laravel version that puts the exception on `ConnectionFailed`) |
| `OWLOGS_AUTO_VALIDATION_FAILED` | `true` | Form validation failures (HTTP `ValidationException` and Livewire components) logged as `validation.failed: <METHOD> <path>` (WARNING) with `fields`, `error_count`, `errors`, `error_bag`, `source`. Never merged by dedup, so repeated invalid submits stay visible. `false` falls back to the plain `http.rejected` line |
| `OWLOGS_AUTO_VALIDATION_MESSAGES` | `true` | Include up to 2 redacted messages (200 chars) per failing field in `validation.failed`; `false` sends the field names only |
| `OWLOGS_AUTO_SCHEDULE`        | `false` | Scheduled task failed (opt-in) |
| `OWLOGS_AUTO_LIVEWIRE_CALL`   | `true`  | Livewire `Component::method` calls as standalone timeline rows (no-op when livewire/livewire is not installed; context enrichment also runs regardless) |
| `OWLOGS_AUTO_GRAPHQL_OPERATION` | `true` | Lighthouse GraphQL operations as standalone timeline rows (no-op when nuwave/lighthouse is not installed; context enrichment also runs regardless) |
| `OWLOGS_AUTO_MODEL_CHANGES`   | `true`  | Eloquent created / updated / deleted (scoped via `model_changes_models`) |
| `OWLOGS_AUTO_EVENT_DISPATCH`  | `true`  | App-level events (excluding framework internals) |

---

## Full configuration reference

All of the following can be overridden in `config/owlogs.php` after publishing.

### Core

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_ENABLED` | `true` | Master kill-switch |
| `OWLOGS_API_KEY` | — | Workspace API key (sent as `X-Api-Key`) |
| `OWLOGS_AUTO_REGISTER_STACK` | `true` | Auto-define the `owlogs` channel and append it to `stack` on boot |
| `OWLOGS_JSON` | `true` | Use JsonFormatter (vs. LineFormatter) |

### Integrations (Livewire / GraphQL)

These rewrite the opaque single-endpoint URIs of Livewire and Lighthouse so the
Owlogs UI groups traces by the actual operation. Each is a no-op when its
package is absent.

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_LIVEWIRE_HOOK` | `true` | Rewrite `/livewire/update` as `POST /livewire — Component::method` (no-op without livewire/livewire) |
| `OWLOGS_GRAPHQL_HOOK` | `true` | Rewrite `/graphql` as `POST /graphql — mutation createReport` and stash the operation breakdown under `extra.graphql_operations` (no-op without nuwave/lighthouse) |
| `OWLOGS_GRAPHQL_IGNORE_INTROSPECTION` | `true` | Skip introspection queries (`__schema` / `__type`) — IDE schema fetches, pure noise |

### Transport (HTTP POST to Owlogs)

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_INGEST_URL` | `https://www.owlogs.com/api/owlogs/ingest` | Ingest endpoint |
| `OWLOGS_COMPRESSION` | `true` | Gzip the request body before POSTing |
| `OWLOGS_QUEUE` | `default` | Queue name for `ShipBufferedLogsJob` |
| `OWLOGS_QUEUE_CONNECTION` | — | Queue connection (null = app default) |
| `OWLOGS_TIMEOUT` | `30` | HTTP timeout in seconds |
| `OWLOGS_MAX_PAYLOAD_BYTES` | `524288` (512 KB) | Hard cap used by the ship job's chunker: any batch larger than this is split into multiple POSTs |

### Interception rules (RGPD)

Your workspace's **interception rules** say which identified values are dropped, masked or partly kept before they are stored: JSON paths in the `context`, `extra`, `request_input`, `job_props`, `measures` and `breadcrumbs` columns, URL query parameters, `ip`, `user_id` and `user_agent`. The agent fetches them from the server and applies them to every row **before it is sent**, so the value never leaves your server.

- **Off the hot path.** Nothing is fetched while you log: the rules are fetched by `ShipBufferedLogsJob`, just before it sends a batch, with a 2 s timeout. Logging is never slowed down, and never fails because of the rules.
- **One fetch per application.** The rules and their `ETag` are kept in the cache store the agent already uses (`owlogs:rules`), refreshed every 10 minutes by whichever worker takes the short `owlogs:rules:lock` first (`If-None-Match` makes an unchanged answer a 304). Many processes and queue workers do not each call the server.
- **Always the last good rules.** A 500, a timeout, invalid JSON or an unexpected body keeps the rules you had and retries after a minute, then 2, 4, 8, up to 10 minutes. A 401, 403, 404 or 410 (a server without rules, a key that cannot read them) waits an hour. Whatever the cause, the rows are sent: the server applies the same rules to what it receives.
- **`hash` rules stay on the server.** The agent never holds the key: it leaves those rules out, and the server pseudonymises the value when it arrives.
- **Cache store required.** The rules are shared through `Cache` (the store `owlogs:doctor` checks for the ship debounce). With the `null` store nothing can be shared, so no rule is fetched.

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_RULES` | `true` | `false` turns the fetch and the rules off |
| `OWLOGS_RULES_URL` | the ingest URL with its trailing `/ingest` replaced by `/rules` | Rules endpoint (set it when your ingest URL does not end with `/ingest`) |

`config('owlogs.rules.refresh_s')` (default `600`) and `config('owlogs.rules.timeout_s')` (default `2`, connect and total) are set in the published config.

A row's JSON columns hold JSON text: a column that a rule changes is written back as compact JSON (an empty object `{}` inside it becomes `[]`), a column no rule changes keeps its bytes. A column that is not valid JSON (a `request_input` cut at 4096 characters) cannot be read by a path rule and is sent as it is.

### Ship debounce (queue → Owlogs)

Multiple flushes within the debounce window collapse to a single `ShipBufferedLogsJob`. The job drains up to `batch_count` rows per run, self-re-dispatches while the store still has rows.

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_SHIP_DEBOUNCE_MS` | `10000` | Delay applied to each ship dispatch; also the effective de-duplication window |
| `OWLOGS_SHIP_BATCH_COUNT` | `256` | Max rows drained (and shipped) per ship-job run |

### Buffer store (cross-process queue of pending rows)

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_BUFFER_STORE` | `redis` | `redis`, `file`, or `memory` |
| `OWLOGS_BUFFER_REDIS_CONNECTION` | `default` | Redis connection name (from `config/database.php`) |
| `OWLOGS_BUFFER_REDIS_KEY` | `owlogs:buffer` | List key used in Redis |
| `OWLOGS_BUFFER_FILE_PATH` | `storage/app/owlogs/buffer.jsonl` | JSONL file path when `buffer_store=file` |

### RAM flush policy (per-process)

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_OCTANE_WINDOW_MS` | `2000` | Octane only: flush RAM when this many ms elapsed since the first buffered record |
| `OWLOGS_OCTANE_BATCH_COUNT` | `20` | Octane only: flush RAM when this many records are buffered |
| `OWLOGS_OCTANE_MEMORY_TRACKING` | `true` | Octane only: log `[octane.req.leak_signal]` (WARNING, `delta_mb`) when a worker keeps more memory after a request than before, for Owlogs' memory tool (`kind=leaks`) |
| `OWLOGS_OCTANE_LEAK_THRESHOLD_MB` | `5` | Octane only: memory growth per request that makes a leak signal |
| `OWLOGS_OCTANE_BOOT_SKIP_MB` | `50` | Octane only: a worker starting a request below this has not warmed up yet, no signal |
| `OWLOGS_FLUSH_STRATEGY` | — | `octane`, `end_of_request`, or unset (auto-detect) |
| `OWLOGS_BATCH_SIZE` | `50` | Hard ceiling: RAM buffer is force-drained when it hits `batch_size * 2` rows (runaway-loop protection) |
| `OWLOGS_MIN_FLUSH_INTERVAL_MS` | `500` | **Removed.** No longer read; safe to delete from `.env` |

### Measurement

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_MEASURE_DB` | `false` | Auto-instrument DB queries |
| `OWLOGS_MEASURE_MEMORY` | `true` | Attach peak memory to each batch |
| `OWLOGS_N_PLUS_ONE_THRESHOLD` | `5` | Identical-SQL count to flag as N+1 |

Individual context fields can be toggled under `config('owlogs.fields')` if you want to opt out of e.g. `ip` or `user_agent`.

### Ignoring noisy URIs

`config('owlogs.ignored_uris')` is a list of path patterns (matched with `Str::is`, so `*` is supported) whose logs are dropped before hitting the transport.

Laravel's `broadcasting/auth` endpoint fires on every websocket handshake and usually has no signal — it is ignored by default. Set `OWLOGS_IGNORE_BROADCASTING=false` to forward it again.

Add your own after publishing the config:

```php
'ignored_uris' => [
    'broadcasting/auth',
    'horizon/*',
    'health',
],
```

| Env var | Default | Description |
|---|---|---|
| `OWLOGS_IGNORE_BROADCASTING` | `true` | Append `broadcasting/auth` to `ignored_uris` |

### Ignoring noisy events

The `event_dispatch` auto-log forwards every app-level event to Owlogs as an `event.dispatched: <ShortName>` entry. Third-party packages that fire an event on every request (e.g. `Spatie\LaravelSettings\Events\SettingsLoaded`) can drown out the signal.

`config('owlogs.ignored_events')` is a list of event class names whose dispatched log is dropped before hitting the transport. It uses the same `Str::is` matcher as `ignored_uris`, so wildcards (`*`) are supported and a single entry can silence a whole package namespace at once.

```php
'ignored_events' => [
    // Exact FQN
    \Spatie\LaravelSettings\Events\SettingsLoaded::class,

    // Whole-namespace wildcard
    'Spatie\\LaravelSettings\\Events\\*',
    'App\\Events\\Internal\\*',
],
```

Notes:

- Only the `auto_log.event_dispatch` listener is filtered. Explicit `Log::*('event.dispatched: ...')` calls go through unchanged.
- Framework / Laravel-package events (`Illuminate\…`, `Laravel\…`, `Livewire\…`, `Filament\…`, `Stancl\…`, etc.) are already filtered internally, no need to list them.
- Per-environment exclusions are just plain PHP — e.g. `'ignored_events' => app()->isProduction() ? [...] : []`.

---

## Payload format

For transparency, here's what each flush POSTs to Owlogs:

```json
{
  "logs": [
    {
      "trace_id": "01JKXZ4…",
      "span_id": "01JKXZ4…",
      "origin": "http",
      "level_name": "ERROR",
      "level": 400,
      "channel": "owlogs",
      "message": "Payment declined",
      "stacktrace": "Stripe\\Exception\\CardException: …",
      "caller_file": "app/Http/Controllers/BillingController.php",
      "caller_line": 87,
      "caller_method": "BillingController@charge",
      "uri": "POST https://app.example.com/billing/charge",
      "route_name": "billing.charge",
      "route_action": "App\\Http\\Controllers\\BillingController@charge",
      "ip": "10.0.0.1",
      "user_agent": "Mozilla/5.0 …",
      "request_input": "{\"amount\":1000,\"currency\":\"EUR\"}",
      "user_id": 42,
      "app_name": "Example App",
      "app_env": "production",
      "app_url": "https://app.example.com",
      "git_sha": "a1b2c3d4",
      "job_class": null,
      "job_attempt": null,
      "queue_name": null,
      "connection_name": null,
      "duration_ms": 147,
      "context": null,
      "breadcrumbs": "[\"CreateOrderAction\",\"ChargeCard\"]",
      "job_props": null,
      "measures": "[{\"label\":\"stripe.charge\",\"duration_ms\":132.1}]",
      "memory_peak_mb": 38,
      "extra": "{\"user\":{\"email\":\"…\"}}",
      "logged_at": "2026-04-16 10:11:12.345"
    }
  ]
}
```

Expected responses:

- `2xx` → the agent moves on (server replies `{"accepted": <count>}`)
- `403` (no active subscription) or `429` (quota exhausted) → the job fails immediately, no retry
- Any other `4xx` → not retried (fix the key / payload)
- `5xx` or network error → retried up to 3 times with backoff `[5, 30, 120]` seconds

---

## Troubleshooting

**Start with the doctor.** It checks every link of the shipping chain in one pass — API key, ingest endpoint (authenticated ping), buffer store, cache debounce, queue connection, worker heuristic, ingest circuit and pending backlog — and exits non-zero only when a check fails (safe for CI):

```bash
php artisan owlogs:doctor
```

Flags: `--reset-circuit` closes a tripped ingest circuit before running the checks; `--queue-timeout=5` sets how long the worker probe waits. Follow up with `php artisan owlogs:emit-test-logs` to push one log of every captured kind and confirm they reach your workspace.

If the doctor comes back clean but something still looks off, the manual checks below cover the usual suspects.

**Jobs pile up in the `failed_jobs` table.** Check the exception: if it's `401` / `403`, your `OWLOGS_API_KEY` is wrong or the key was rotated — regenerate it from your workspace and update `.env`.

**Logs never arrive.** Run `php artisan queue:work` — without a worker, the dispatched `ShipBufferedLogsJob` will never execute and rows pile up in the store. Also verify `OWLOGS_API_KEY` is set (empty key = silent no-op), and that `LOG_CHANNEL=stack` (or `LOG_CHANNEL=owlogs`) — if `LOG_CHANNEL` points to a non-stack channel (e.g. `single`), the auto-registered `owlogs` entry in `stack` is bypassed.

**Too many `ShipBufferedLogsJob` in the queue.** The debounce marker (`Cache::add`) needs a shared persistent cache. Check `CACHE_STORE` (Laravel 11+) / `CACHE_DRIVER` — if it's `array`, each PHP request has its own marker and no de-duplication happens. Switch to `redis`, `file`, `database`, or `memcached`.

**Rows stuck in the buffer.** Inspect the store directly:

```bash
# Redis
redis-cli LLEN owlogs:buffer
redis-cli LRANGE owlogs:buffer 0 0

# File
wc -l storage/app/owlogs/buffer.jsonl
```

A non-zero `LLEN` with no ship job in the queue usually means the cache marker is stale (e.g. the previous ship job crashed before releasing it). Run `php artisan cache:forget owlogs:ship:pending` to clear it — the next flush will re-arm dispatch.

**Octane complains about bindings.** The agent does not use container / request / config injection in singletons. If you see such warnings, they come from elsewhere in your app.

**Caller location is wrong.** If your logs go through a custom wrapper class, add its path to `config('owlogs.caller.ignore_paths')` so the frame-walker skips over it.

---

## Security

- **Redaction** is centralised in `config('owlogs.redaction')` and applied to everything the agent captures: request input, log context/extra, Livewire call params and model-change attributes. Never edit vendor files — publish the config and extend the lists:
  - `builtin` (`OWLOGS_REDACT_BUILTIN`, default `true`) — the list of key names built into the agent, shared by every Owlogs agent. A key is split into words (on any separator and on camelCase), so `cardNumber`, `card_number` and `X-Card-Number` are the same key. A matching key has its whole value (nested arrays included) replaced by `mask` (default `********`). It covers:
    - secrets: `password`, `passphrase`, `secret`, `token`, `key`, `authorization`, `cookie`, `credential`, `signature` (`Stripe-Signature`), `csrf`, `jwt`, `bearer`, session ids, connection strings and DSNs;
    - payment, Cashier and Stripe: `card`, `card_number`, `cvc`/`cvv`, expiry fields, `last4`, `pm_type`, `pm_last_four`, `stripe_id`, `payment_method`, `billing_details`, `customer_email`/`name`/`phone`/`address`, `receipt_email`;
    - one-time codes and 2FA: `otp`, `totp`, `mfa`, `2fa`, `pin`, two-factor, recovery, backup, verification and security codes;
    - bank: `iban`, `bic`, `swift`, `rib`, account and routing numbers;
    - identity: `ssn`, `nir`, `nif`, `nino`, `passport`, `tax_id`, `national_id`.

    Short words only match as whole words: `pin` hides `user_pin` but not `shipping`.
  - `key_patterns` — your own extra key names, added to the built-in list (empty by default). Case-insensitive; a key matches when its words, joined without separators, contain the pattern. A published config that still lists the former eight defaults keeps working: they are now redundant.
  - `values` (`OWLOGS_REDACT_VALUES`, default `true`) — card numbers (13-19 digits, Luhn-valid), IBANs and JWTs found in any other string value are replaced by `mask`.
  - `value_regexes` — PCRE patterns applied to every captured string value regardless of its key; each match is replaced by `mask`, e.g. `'/\bFR\d{9}\b/'`. Empty by default.

  The query string of the request uri is covered too: the value of a sensitive parameter (`?access_token=...`) is masked. Set `builtin` to `false` to rely on `key_patterns` alone.
- **Interception rules** (`config('owlogs.rules')`): the drop / mask / partial rules of your workspace are fetched in the background and applied to each row before it is sent, so identified values (a JSON path, a URL parameter, `ip`, `user_id`, `user_agent`) never leave your server. See [Interception rules](#interception-rules-rgpd). Disable with `OWLOGS_RULES=false`.
- **Sampling** (`config('owlogs.sampling')`) trims volume before anything is buffered or shipped: `levels` sets a per-level keep probability (`OWLOGS_SAMPLE_DEBUG=0.1` keeps 10 % of debug rows), and `traces` maps URI patterns to trace-level sample rates — the decision is derived from the `trace_id`, so a kept trace keeps all its rows and a dropped trace disappears entirely.
- **HTTPS**: traffic is sent over TLS to `https://www.owlogs.com` with Laravel's default HTTP client verification.
- **Authentication**: every request carries the `X-Api-Key` header. Rotate the key from your workspace and update `OWLOGS_API_KEY` to invalidate.
- **No global state**: all tracing IDs live in Laravel's `Context` which is reset between requests / jobs.

---

## Contributing

This repository is a published copy, rewritten at each release: pull requests are not merged here. Please open an issue instead.

## License

[MIT](LICENSE) © [Skeylup](https://www.owlogs.com)
