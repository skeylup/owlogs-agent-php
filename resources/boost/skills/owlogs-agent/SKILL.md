---
name: owlogs-agent
description: 'ACTIVATE when the user asks to add logging, instrument a Laravel app, improve observability or trace a workflow, or mentions owlogs, Owlogs, OWLOGS_, skeylup/owlogs-agent-php, Skeylup\OwlogsAgent, Measure::, HasLogContext or config/owlogs.php. Also activate when writing or changing controllers, Livewire components, actions, services, jobs, listeners, observers, commands or webhooks in a project that uses skeylup/owlogs-agent-php, and when the user asks "where should I log this?", "add observability to this flow", "trace this request". Guides the agent to add only decision logs (refusals, branches, external results, skips, fallbacks, batch results, swallowed exceptions, sensitive actions, webhooks) that the automatic collection cannot see, so each trace reads as a complete story. For a first or full setup of a project, use the owlogs-setup skill instead. Do NOT activate for log-level or logging-config questions unrelated to app code, nor for other log shippers (Sentry, Flare, Bugsnag, Papertrail, ELK).'
license: MIT
metadata:
  author: skeylup
  homepage: https://www.owlogs.com
---

# Owlogs agent: decision logs in everyday code

You are writing code in a Laravel project that uses `skeylup/owlogs-agent-php`. A trace (one request, job or command and everything it triggers) must read as a complete story: what happened and why. The agent writes the skeleton on its own; you add only the decisions it cannot see.

For a first setup, or to review a whole project (workflow map, automatic collection, users, noise, privacy, measures), use the **owlogs-setup** skill.

## Before you add a line

1. Read `docs/owlogs.md` if it exists: the project's message names, its closed lists of reasons, and the refused proposals (never add those).
2. Check the line is not already written by the agent (below).
3. Apply the test: *without this line, can someone reading the trace still tell why the workflow ended the way it did?* If yes, do not add it.
4. When the user asked for a feature or a fix, add the decision lines it needs as part of the change and list them in your summary. When the user asked only for logging, show each line and ask before adding it.

## What the agent already writes (never duplicate)

- Context on every line: `trace_id`, `span_id`, `origin`, `user_id` (and `extra.user` with `HasLogContext`), route, IP, duration, git SHA, the request input with secrets masked; job class, attempt and queue; command name and arguments.
- One `trace_id` from the request through its events, sync and queued jobs and nested commands. Never pass trace ids to jobs by hand, and never call `Context::flush()` in app code: it cuts the trace.
- Timing of every request, command, scheduled task and job, and your `Measure` spans, sent with or without a log line after them.
- Lines on by default (`config/owlogs.php → auto_log`): `route.matched`, `job.*`, `auth.*`, `mail.sent`, `notification.*`, `db.slow_query`, `http.error` and `http.connection_failed` (the `Http` facade, failures only), `http.response` (4xx/5xx), `http.rejected` (401, 403, 419, `abort()`), `validation.failed`, `model.*` changes, `event.dispatched`, `livewire.call`, `graphql.operation`. Off by default: `schedule.failed`, `db.migration`, `db.transaction.*`, `cache.*`.
- Stack traces of `Log::error(..., ['exception' => $e])`, `report($e)` and unhandled exceptions.

## The ten kinds of decision lines

| Kind | Typical spot |
|---|---|
| 1. Business refusal | An early return or redirect with an error for a business reason (not validation, not `abort()`). |
| 2. Branch that changes the outcome | `if`/`match` on a plan, status, flag or threshold choosing a different path. |
| 3. State change with a cause | A status transition whose trigger or reason is not in the trace. |
| 4. Result of an external call | SDK calls (Stripe, AWS, AI APIs) and the success path of calls whose answer drives what follows. |
| 5. Skip or idempotence | `if ($alreadyDone) return;`, nothing to do, lock not acquired, duplicate. |
| 6. Fallback or degraded path | A `catch` returning a default, a backup provider, a stale cache served. |
| 7. Result of a batch | One line per loop with counts, never one per item. |
| 8. Exception caught and dropped | A `catch` with no `report()`, no log, no rethrow. |
| 9. Sensitive action (audit) | Roles, permissions, exports, deletions, security or billing settings, impersonation. |
| 10. Incoming webhook | What the app did with the event: type, provider id, outcome. |

Examples for each: the owlogs-setup skill's [references/catalogue.md](../owlogs-setup/references/catalogue.md).

## Line rules

- **Message**: the style of `docs/owlogs.md` or of the project's existing lines when there is one; otherwise a stable `domain.event` name in snake case (`checkout.payment_declined`). Never with values inside: values go in the context, so Owlogs can group and count the line.
- **reason**: one value from a closed list (an enum, constants or the list in `docs/owlogs.md`), never free text.
- **Context**: ids and `HasLogContext` models (`['order' => $order]`), plus the few values the decision used. The current user is attached already: never pass `['user' => auth()->user()]`.
- **Level**: `info` for a normal decision or outcome; `warning` for a refusal, an unusual skip, a fallback; `error` for a failure someone must act on, with `'exception' => $e`; `critical` for data integrity or money at risk.
- **Never** log: reads, rendering (`mount()`, `render()`, `build()`), "got here" lines, a line before a `throw`, a line per loop iteration, framework internals, anything already in the list above.

```php
if (! $order->isRefundable()) {
    Log::warning('refund.refused', ['order' => $order, 'reason' => 'outside_refund_window']);
    return back()->withErrors(['refund' => __('This order can no longer be refunded.')]);
}
```

## Never in a log, a measure or `toLogContext()`

- Secrets: API keys, tokens, JWTs, `.env` values, hashed passwords, 2FA seeds, signing secrets, OAuth nonces.
- Full card numbers, IBANs, CVV (last 4 digits at most).
- Raw request bodies and raw third-party responses (they often hold keys or personal data).
- Personal data beyond the line's purpose.
- Closures, resources, file handles, arrays of full models (use `HasLogContext`, or `['ids' => [...]]`).
- Uploaded file contents (name, size and sha256 only).

If you would not paste the line in a shared team channel, do not log it.

## Tools

```php
use Illuminate\Support\Facades\Log;
use Skeylup\OwlogsAgent\Measure;
use Skeylup\OwlogsAgent\Contracts\HasLogContext;
```

- `Log::info('payment.captured', ['order' => $order, 'charge_id' => $charge->id]);`
- `Measure::track('stripe.charge', fn () => $stripe->charges->create([...]), ['cents' => $cents]);` times an external call or a heavy step.
- `Measure::checkpoint('flag.resolved', ['flag' => 'new_checkout', 'value' => true]);` marks a frequent decision without a log line.

## References

- [references/per-layer.md](references/per-layer.md): where the line goes in Livewire, GraphQL, controllers, actions and services, inheritance, jobs, scheduled tasks, listeners and observers, mail, middleware, webhooks, admin and impersonation, bulk operations, files, tests.
- [references/has-log-context.md](references/has-log-context.md): what `toLogContext()` returns, priority order, checklist, tenants.
- [references/measure.md](references/measure.md): `Measure::track`, `start`/`stop`, `checkpoint`, labels, meta, what to wrap.

## Settings you may need

- A noisy event or job: `ignored_events`, `ignored_jobs` (lists in the published `config/owlogs.php`, `php artisan vendor:publish --tag=owlogs-agent-config`).
- Model lines limited to the domain models: `auto_log.model_changes_models`.
- Scheduled task failures: `OWLOGS_AUTO_SCHEDULE=true`.
- Query spans and N+1 detection: `OWLOGS_MEASURE_DB=true`, best tried in staging first.

Keep edits minimal: do not refactor, rename or move code while adding lines.
