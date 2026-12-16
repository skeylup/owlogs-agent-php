# Catalogue of decision logs

Ten kinds of lines are worth adding by hand. Each one records a decision or an outcome the agent cannot see on its own. Show all ten to the user for each workflow, with what you found in their code, before proposing anything.

## What the trace already holds: never duplicate it

The agent writes these lines on its own (details in [auto-collection.md](auto-collection.md)). Read them as the skeleton of the trace:

| Already in the trace | So do not add |
|---|---|
| The request (method, route, user, duration, input), `route.matched` | "Controller reached", "Request received" |
| `job.dispatched`, `job.started`, `job.completed`, `job.failed`, `job.retrying` | "Job started", "Job done" |
| `event.dispatched: OrderPaid` with the event's public scalar properties and models | "Event fired" |
| `model.created`, `model.updated [status]` (debug, if the model is covered), `model.deleted` | A line that only repeats a save |
| `mail.sent`, `notification.sent`, `notification.failed` | "Mail sent" |
| `http.error` (an `Http::` call answered 4xx/5xx), `http.connection_failed` | "API call failed" for the `Http` facade |
| `http.response` (the app answered 4xx/5xx), `http.rejected` (401, 403, 419, `abort()`), `validation.failed` with field names | "Validation failed", "Unauthorized" |
| `auth.login`, `auth.failed`, `auth.logout`, `auth.password_reset`, `auth.email_verified` | "User logged in" |
| Exceptions that reach the handler, with their stack trace | A log right before `throw` |

The agent does **not** see: why a branch was taken, a refusal that returns a normal page, a successful call made through an SDK (Stripe, AWS, OpenAI...), a skip, a fallback, a loop's result, an exception caught and dropped, who did a sensitive action on what.

## The ten kinds

### 1. Business refusal

**Look for:** an early return or redirect with an error for a business reason: `return back()->withErrors(...)`, `->with('error', ...)`, `return response()->json([...], 409)`, `if (! $order->isRefundable()) return ...`. Plain validation and `abort()` are already covered: skip them.

```php
if (! $order->isRefundable()) {
    Log::warning('refund.refused', ['order' => $order, 'reason' => 'outside_refund_window', 'days' => $order->ageInDays()]);
    return back()->withErrors(['refund' => __('This order can no longer be refunded.')]);
}
```

### 2. Branch that changes the outcome

**Look for:** `if`, `match` or `switch` on a plan, a status, a type, a feature flag, an amount threshold or a score, where each branch does something different (a different provider, queue, price, flow).

```php
$lane = $order->total_cents > 100_000 ? 'manual_review' : 'auto_approve';
Log::info('order.routed', ['order' => $order, 'lane' => $lane, 'total_cents' => $order->total_cents]);
```

A decision taken on every request in a hot path (a cache choice, a flag read on each call) is better as `Measure::checkpoint('flag.resolved', [...])`: visible in the trace, no log row.

### 3. State change with a cause

**Look for:** status transitions (`->update(['status' => ...])`, `markAsPaid()`, a state machine). If `model.updated` already shows the change and the trace makes the cause obvious, skip it. Propose a line when the **cause** is not in the trace: who or what triggered it, and why.

```php
$subscription->cancel();
Log::info('subscription.cancelled', ['subscription' => $subscription, 'reason' => $reason, 'by' => 'customer']);
```

### 4. Result of an external call

**Look for:** SDK calls (`\Stripe\`, `Aws\`, `OpenAI`, mail or SMS providers' clients), and the success path of `Http::` calls whose answer drives what happens next. Log the business result and the provider's reference, never the raw response.

```php
$charge = Measure::track('stripe.charge', fn () => $stripe->charges->create($payload));
Log::info('payment.captured', ['order' => $order, 'charge_id' => $charge->id, 'amount_cents' => $charge->amount]);
```

```php
} catch (CardException $e) {
    Log::warning('payment.declined', ['order' => $order, 'reason' => $e->getDeclineCode() ?? 'card_error']);
    throw $e;
}
```

### 5. Skip, idempotence, nothing to do

**Look for:** `if ($alreadyProcessed) return;`, `if ($items->isEmpty()) return;`, a `firstOrCreate` that found the row, a lock not acquired, a duplicate webhook. Without a line, the trace just stops and nobody knows whether it worked.

```php
if ($invoice->sent_at !== null) {
    Log::info('invoice.send_skipped', ['invoice' => $invoice, 'reason' => 'already_sent']);
    return;
}
```

### 6. Fallback or degraded path

**Look for:** a `catch` that returns a default, a second provider tried after the first, a cached value served because the source failed, a feature turned off on error.

```php
} catch (ConnectionException $e) {
    Log::warning('shipping.rates_fallback', ['reason' => 'carrier_unreachable', 'carrier' => 'ups', 'exception' => $e]);
    return $this->flatRates();
}
```

### 7. Result of a batch

**Look for:** loops in jobs, commands and imports. One line for the whole batch with its counts; a line per item only for the items that failed.

```php
Log::info('import.completed', ['import_id' => $import->id, 'rows' => $rows, 'created' => $created, 'skipped' => $skipped, 'failed' => $failed]);
```

### 8. Exception caught and dropped

**Look for:** `catch (\Throwable|\Exception ...)` blocks with no `report()`, no log and no rethrow. The failure never reaches the trace.

```php
} catch (\Throwable $e) {
    Log::error('avatar.resize_failed', ['user' => $user, 'exception' => $e]);
    return null;
}
```

Leave `report($e)` and rethrows alone: they already reach the trace.

### 9. Sensitive action (audit)

**Look for:** roles and permissions changed, data exported, accounts or data deleted, API keys created, settings with a security or billing effect, impersonation. The user who acts is in the trace already; log the target and what changed.

```php
Log::info('team.role_changed', ['team_id' => $team->id, 'member_id' => $member->id, 'from' => $old, 'to' => $new]);
```

### 10. Incoming webhook

**Look for:** webhook controllers and their jobs. Log what the app did with the event: its type, the provider's event id, the outcome (`processed`, `ignored`, `duplicate`).

```php
Log::info('stripe.webhook_handled', ['type' => $event->type, 'event_id' => $event->id, 'outcome' => 'processed']);
```

## Line rules

- **Message**: the project's existing style when it has one (`'[checkout.payment_declined] card refused'`); otherwise `domain.event` in snake case: `checkout.payment_declined`. Always stable, with no value inside: never `"Payment declined for order 42"`. Owlogs groups and counts lines by message.
- **reason**: one value from a closed list (an enum, constants, or a list written in `docs/owlogs.md`), so it can be counted.
- **Context**: ids and `HasLogContext` models; the few values the decision used; never a whole request, response or model array.
- **Level**: `info` for a normal decision or outcome; `warning` for a refusal, a skip that should not happen often, a fallback; `error` for a failure someone must act on, with `'exception' => $e`.
- **Never**: a line per loop iteration, a line for a read, "got here" lines, a new line right before a `throw`, a secret, a token, a full card number or IBAN, a raw payload. The project's existing lines stay as they are.

## Considered, not proposed

Say what you left out and why, so the user can disagree. A typical case:

```php
Log::info('[stripe.invoice_paid]', ['invoice_id' => $id, 'tenant_id' => $tenant?->id]);
if (! $tenant) {
    return;   // skip: but the line above already shows tenant_id null, so the reader can tell
}
```

Not proposed: the line just before already tells why nothing followed.

## How to present a proposal

```
[4. Result of an external call] app/Services/PaymentService.php:58
    55 | $charge = $this->stripe->charges->create([
    56 |     'amount' => $order->total_cents,
    ...
Add after line 61:
    Log::info('payment.captured', ['order' => $order, 'charge_id' => $charge->id, 'amount_cents' => $charge->amount]);
Answers: was the customer charged, how much, and with which Stripe charge?
In the trace: ... event.dispatched: OrderPlaced → payment.captured → job.dispatched: SendReceipt
```

A proposal that needs a **minimal edit** shows it as a diff, flagged as such:

```
[3. State change with a cause] app/Listeners/HandleStripeWebhook.php:448 (minimal edit: keep the row count)
-    UsageRecord::query()->where('stripe_invoice_id', $invoiceId)->update(['invoiced_at' => null]);
+    $reopened = UsageRecord::query()->where('stripe_invoice_id', $invoiceId)->update(['invoiced_at' => null]);
+    Log::info('usage.records_reopened', ['invoice_id' => $invoiceId, 'records' => $reopened]);
```

Then ask: yes, no, or change (message, level, keys).
