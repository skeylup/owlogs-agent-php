# Project memory: `docs/owlogs.md`

The setup keeps its decisions in `docs/owlogs.md`, in the project, so a later run (or a teammate's) starts from them instead of starting over. The `owlogs-agent` skill reads it too before adding a log.

- Read it before phase 0. Follow its conventions; never propose an item of "Refused" again unless the user asks.
- Create it in phase 0, with the user's yes. Update it at the end of each phase.
- Keep it short and factual: no code, no secrets, no personal data.
- If the project already documents its logging elsewhere, ask whether to use that file instead.

## Template

```markdown
# Owlogs: logging decisions

Maintained with the owlogs-setup skill. Edit it freely: the skill reads it first.

## Workflows

| Workflow | Entry points | Status | Reviewed |
|---|---|---|---|
| Checkout | `app/Http/Controllers/CheckoutController.php:31`, `app/Jobs/CapturePayment.php` | covered | 2026-12-16 |
| Stripe webhook | `app/Http/Controllers/StripeWebhookController.php:18` | to do | |

## Conventions

- Messages: `<domain>.<event>` in snake case, no values inside (`checkout.payment_declined`).
- Domains: `checkout`, `payment`, `invoice`, `stripe`.
- Reasons (closed lists):
  - `refund.refused`: `outside_refund_window`, `already_refunded`, `disputed`.

## Settings

- 2026-12-16: `OWLOGS_AUTO_SCHEDULE=true`, the app has a schedule.
- 2026-12-16: `model_changes_models` limited to Order, Invoice, Subscription.

## Refused (do not propose again)

- 2026-12-16: `cart.loaded` in `app/Http/Controllers/CartController.php:22`: "a read, not a decision".
```
