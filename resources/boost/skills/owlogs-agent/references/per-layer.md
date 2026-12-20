# Per-layer rules: where the log goes

A request crosses several layers (controller → action → service → external call). The agent already writes the skeleton of the trace (route, events, jobs, model changes, mails, failures). Add a line only at the layer that **takes a decision** or **sees an outcome** the skeleton cannot show, once, at the highest meaningful boundary. Message names follow `domain.event` (see the skill's line rules).

### Livewire components

Every Livewire call goes through `/livewire/update`. The agent rewrites the URI as `POST /livewire — Component::method`, stores the calls in `extra.livewire.calls`, and writes a `livewire.call: Component::method` line (debug) per call. Saves on covered models give `model.updated [fields]`. So the *who*, *which component* and *what changed* are already in the trace.

#### What deserves a line

| Hook | Log? | Notes |
|---|---|---|
| Action method (`wire:click`, `wire:submit`) | Only for a decision or an unseen outcome | A refusal, a branch, an external result, a skip. Not "saved". |
| `updated*` lifecycle (`updatedFooBar()`) | Rarely | Only if it triggers a real side effect with a decision. |
| `wire:model.live` (every keystroke) | Never | Log the commit's decision, never the typing. |
| `mount()`, `render()`, computed properties | Never | They re-run on every poll and refresh. |
| `hydrate()`, `dehydrate()`, `placeholder()` | Never | Framework internals and rendering. |

```php
public function publish(): void
{
    if (! $this->post->author->hasVerifiedEmail()) {
        Log::warning('post.publish_refused', ['post' => $this->post, 'reason' => 'author_unverified']);
        $this->addError('publish', __('Verify your email first.'));
        return;
    }

    $this->post->publish();
}
```

The successful path needs no line: `livewire.call: PostEditor::publish` and `model.updated: Post#12 [status, published_at]` tell it.

#### Validation and polling

- Livewire validation failures are logged by the agent (`validation.failed`, with the fields). Add nothing.
- `wire:poll` re-runs `render()`: never log there. If a polled action has a side effect, log only when the state actually changed and a decision was taken.

### GraphQL operations (Lighthouse)

Every operation goes through `POST /graphql`. With `nuwave/lighthouse` installed, the agent rewrites the URI to `POST /graphql — mutation createReport`, stores the operations in `extra.graphql_operations` and writes a `graphql.operation` line (debug).

| Site | Log? | Notes |
|---|---|---|
| Mutation resolver | Only for a decision or an unseen outcome | Same rules as a controller action. |
| Query resolver | Never | A read. |
| Field resolver | Never | Runs once per field per row. |
| Introspection | Never | Skipped by the hook (`OWLOGS_GRAPHQL_IGNORE_INTROSPECTION=true`). |

Never put GraphQL variables (ids, emails, values) in the URI or another grouping field: they go in the context of a line.

### Controllers (classic HTTP)

The route, user, input, status and duration are captured, and so are validation failures, `abort()` and authorization refusals.

- `index` and `show`: never (reads), unless the read is the business action (an export, a report on someone else's data).
- `store`, `update`, `destroy`: no "created/updated" line when `model_changes` covers the model. A line when the controller decides something (a refusal that returns a normal page, a branch, a skip).
- Custom verbs (`/orders/{order}/refund`): the decision and its reason (`order.refunded` with `reason`), because the cause is not in the model change.

### Actions, services, use cases

The natural place for decision lines: the service is called from several entry points (controller, command, job), so a line there tells the same story everywhere.

```php
final class RefundOrderAction
{
    public function handle(Order $order, int $cents, RefundReason $reason): Refund
    {
        $refund = Measure::track('stripe.refund', fn () => $this->stripe->refunds->create([/* ... */]), ['cents' => $cents]);
        $order->update(['status' => 'refunded']);

        Log::info('order.refunded', [
            'order' => $order,
            'refund_id' => $refund->id,
            'cents' => $cents,
            'reason' => $reason->value,
        ]);

        return $refund;
    }
}
```

Here the line earns its place: the Stripe SDK call is invisible to the agent, and the reason is not in the model change.

- Private helpers: never.
- A method with several outcomes (created or already existed, sent or skipped): one line per branch that matters, not one generic "done".
- At most one line per decision; a method that only saves a covered model needs none.

### Class inheritance (template methods)

A line in the parent's template method covers every subclass. Use `static::class`, never `self::class`, so the trace names the concrete class.

```php
abstract class BaseImporter
{
    public function import(string $path): ImportResult
    {
        $result = Measure::track('import.run', fn () => $this->run($path), ['driver' => static::class]);

        Log::info('import.completed', [
            'driver' => static::class,
            'rows_ok' => $result->ok,
            'rows_failed' => $result->failed,
        ]);

        return $result;
    }

    abstract protected function run(string $path): ImportResult;
}
```

### Jobs

The agent writes `job.dispatched`, `job.started`, `job.completed`, `job.failed`, `job.retrying` with the class, queue and attempt, linked to the trace that queued the job. `job.exception` (each attempt that threw) is a warning while the job will be retried; `job.failed` and a final `job.exception` are errors.

- In `handle()`: the business result when the job produces one (counts, the external reference, a skip and its reason).
- In `failed()`: no line repeating `job.failed`. A line only for what the app does about it (a refund, a customer notified), with its decision.
- Chains: each job tells its own result; they share the trace.
- Batches (`Bus::batch`): one line in `then()`, `catch()` or `finally()` for the batch's result.
- Delayed dispatch: the reason for the delay, which the trace cannot guess:
  ```php
  ProcessExportJob::dispatch($export)->delay(now()->addHour());
  Log::info('export.delayed', ['export' => $export, 'reason' => 'rate_limited', 'delay_s' => 3600]);
  ```
- Owlogs pipeline code (inside `RemoteHandler::suppressedWhile()`) must not log business lines: use `Measure::checkpoint`.

### Scheduled tasks

With `OWLOGS_AUTO_SCHEDULE=true` the agent logs failures. In the command's `handle()`:

- A task that does nothing most of the time: no line on the empty pass; one when it acts, with its counts.
- A task with side effects: one line per run with counts.
- A long task: `Measure::track` around each phase.

```php
$charged = Measure::track('billing.daily_run', fn () => $this->chargeDueSubscriptions());
Log::info('billing.daily_run_completed', ['charged' => $charged->count(), 'failed' => $charged->failed()]);
```

### Listeners and observers

Events are logged by the agent (`event.dispatched` with their scalar properties and model ids), and so are mails and notifications. A listener deserves a line when it **decides** something:

```php
public function handle(OrderShipped $event): void
{
    if ($event->order->customer->prefersNoEmails()) {
        Log::info('order.shipping_notice_skipped', ['order' => $event->order, 'reason' => 'customer_opted_out']);
        return;
    }

    $event->order->customer->notify(new ShippingNotice($event->order));
}
```

Observers:

- `created`, `updated`, `deleted`: only if `model_changes` does not cover the model; otherwise it is a duplicate.
- `creating`, `updating`, `deleting`: never (they may be rolled back).
- `forceDeleted`: a line, even when covered; it cannot be undone.

### Mailables and notifications

Sending is logged by the agent. Never log in `build()`, `via()` or `toMail()` (rendering). Log the **decision** to send or not, upstream.

### Middleware

Plumbing: no "passed middleware X". Exceptions:

- A custom rate limiter fired: `Log::warning('rate_limit.hit', ['limiter' => 'exports', 'route' => $route])`.
- An IP block or geofence: `Log::warning('request.blocked', ['reason' => 'geo', 'country' => $country])`.
- A custom guard that refuses without firing Laravel's auth events.

### Custom validation rules

No line in the rule: the agent logs validation failures with their fields.

### Webhooks and idempotency

Log what the app did with the event, with the provider's id: it is how retries are matched and the provider's dashboard is searched.

```php
Log::info('stripe.webhook_handled', ['type' => $event->type, 'event_id' => $event->id, 'outcome' => 'processed']);
```

A duplicate: the same line with `'outcome' => 'duplicate'`. For webhooks **you** send: the destination, the status code and the outcome (`delivered`, `retrying`, `abandoned`).

### Admin actions and impersonation

Low volume, high value: always a line for role or permission changes, admin-initiated plan changes, feature flag or setting changes, quota overrides, suspensions and bans (`warning`), data exports on someone else's behalf.

During impersonation `auth()->user()` is the impersonated user, so every line is attributed to them. Two boundary lines let an auditor rebuild the session:

```php
Log::info('impersonation.started', ['impersonator' => $admin, 'impersonated' => $target, 'reason' => $reason]);
Log::info('impersonation.ended', ['impersonator' => $admin, 'impersonated' => $target, 'duration_s' => $seconds]);
```

### Bulk operations

One line for the batch, never one per row: count, criteria, outcome.

```php
$count = User::where('plan', 'free')->where('last_seen_at', '<', now()->subYear())->update(['status' => 'dormant']);
Log::info('users.marked_dormant', ['count' => $count, 'inactive_months' => 12]);
```

When items fail: the failed ids if there are few (under 50), otherwise a count, and one `error` line per kind of failure.

### Files (import, export, upload, download)

- Exports and imports: one result line with row counts and bytes; `Measure::track` around the build. Never a line per row.
- Uploads: file name, size and sha256, never the content.
- Downloads: only sensitive files (personal data exports, invoices).

### Tests

Leave logging on in tests: the `testing` channel does not ship, and the lines help diagnose a failing test. External calls are faked in tests anyway.
