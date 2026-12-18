# Noise and privacy

## Noise: lines nobody will read

Look for, in the code and the routes:

- Health and monitoring endpoints: `/up`, `/health`, `/status`, `/ping`, Horizon, Telescope and Pulse routes if they are exposed.
- Polling: `wire:poll` components, routes a front end calls every few seconds (`/notifications/unread`, `/api/*/status`).
- Infrastructure jobs from packages (backups, media conversions, search indexing, Scout, activity log pruning) and technical events fired in loops.
- With MCP connected: `top-messages-tool` (the loudest messages), `traffic-overview-tool` (routes and jobs by volume), `list-field-values-tool` on `uri` or `job_class`.

The tools, from the bluntest to the finest:

| Need | Setting |
|---|---|
| Never send anything about a path | `ignored_uris` (`'up'`, `'health*'`), matched with `Str::is` |
| Keep a slice of a loud path, whole traces only | `sampling.traces` (`'api/notifications/*' => 0.05`) |
| Drop an application event from `event.dispatched` | `ignored_events` (class names, wildcards) |
| Drop a package's job lines | `ignored_jobs` (class prefixes, `'Spatie\\Backup\\'`) |
| Fewer debug or info lines overall | `sampling.levels` (`OWLOGS_SAMPLE_DEBUG=0.1`) |
| Fewer model lines | `model_changes_models` (the domain models only) |

Each proposal says what it removes and why nobody needs it. Never ignore a path or a job that belongs to a workflow chosen in phase 0.

## Privacy: what must not leave the app

What the agent masks already, in request input, log context, Livewire call parameters, model attributes and the uri query string: a built-in list of key names (`redaction.builtin`, on by default; keys are split into words, so `cardNumber` and `card_number` match alike and `pin` does not match `shipping`) covering secrets (`password`, `secret`, `token`, `key`, `authorization`, `cookie`, `signature`), payment, Cashier and Stripe data (`card`, `cvc`, `last4`, `pm_type`, `pm_last_four`, `stripe_id`, `payment_method`, `billing_details`, `receipt_email`), one-time codes and 2FA (`otp`, `pin`, recovery codes), bank data (`iban`, `bic`, account numbers) and identity numbers (`ssn`, `nir`, `passport`). A matching key has its whole value replaced by `redaction.mask`. `redaction.key_patterns` (empty by default) adds the project's own key names to that list. `redaction.values` (on by default) masks card numbers, IBANs and JWTs found in any string value, and `value_regexes` (empty by default) masks other patterns there.

Look for what this project adds:

1. Sensitive field names in form requests (`rules()`), `$fillable`, `$casts` (`encrypted`), migrations and API resources: health data, identity numbers (`ssn`, `nir`, `passport`), bank data (`iban`, `bic`, `account_number`), birth dates, precise addresses or locations, phone numbers.
2. Free text where such data may hide (comments, notes, messages): card numbers, IBANs and JWTs are already masked there; add a `value_regexes` entry for other identifiers the app handles (national ids, internal account numbers).
3. `http.error` lines keep up to 500 characters of the failing response body: say so when the app calls APIs that answer with personal data. Incoming webhooks are the mirror case: `fields.request_input` sends the provider's payload (a Stripe event holds the customer's name, email and address) on every line of the webhook's trace.
4. `fields.request_input`, `fields.ip`, `fields.user_agent`: propose turning one off only if the user's privacy policy requires it; say what the traces lose.

Substring matching has side effects: `key` also masks `keyword`, `monkey_count` or `cleared_keys`. Scan the context keys of the project's existing `Log::` calls for ones the built-in list hides by accident, and say which. Propose only `key_patterns` entries the built-in list lacks (the project's own field names); `builtin` can be turned off only if the user wants to own the whole list.

Propose each addition with the field and the `path:line` where it appears. Nothing is removed from the default lists.
