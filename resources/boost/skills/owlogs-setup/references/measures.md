# Measures

A measure times a step and travels with its trace: no log line is needed to send it. Owlogs aggregates measures by label (count, p50, p95) and shows them on the trace's timeline. The full API is in the `owlogs-agent` skill's `references/measure.md`.

## What to measure

1. **External calls the agent does not time**: SDK calls (Stripe, AWS S3, OpenAI or another AI API, a search engine, an SMS or mail provider's client). Calls made with Laravel's `Http` facade are timed as part of the request but not one by one: measure the ones that matter.
2. **Heavy units of work**: PDF or spreadsheet generation, exports, imports, report builds, image or video processing, a long calculation.
3. **Hot paths the user worries about**: ask. With MCP: `analyze-route-performance-tool`, `list-slow-traces-tool` and `analyze-measures-tool` show where time goes today.

Do not measure: single queries (use the setting below), cheap in-memory code, each iteration of a loop (measure the loop).

## How

```php
use Skeylup\OwlogsAgent\Measure;

$pdf = Measure::track('invoice.render_pdf', fn () => $this->renderer->render($invoice), ['invoice_id' => $invoice->id]);
```

- `Measure::track($label, $callback, $meta)`: the default; returns the callback's result, stops even on an exception.
- `Measure::start($label, $meta)` and `Measure::stop($label, $extraMeta)`: when start and end are in different places; wrap in `try`/`finally`.
- `Measure::checkpoint($label, $meta)`: an instant marker, for a frequent decision that does not deserve a log line.

Labels: `vendor.action` or `domain.action` (`stripe.charge`, `s3.upload`, `report.build`), stable, never with an id inside (ids go in the meta). Do not use the labels the agent keeps for itself: `request`, `command`, `scheduled_task`, `job`, `db`, `n+1`.

## Settings

| Setting | Default | Effect |
|---|---|---|
| `OWLOGS_MEASURE_DB` | off | A span per query and N+1 detection. Try it in staging first: it adds work on every query. |
| `OWLOGS_N_PLUS_ONE_THRESHOLD` | 5 | With query spans on, the same query shape run this many times in a request or job is flagged as an N+1. |
| `OWLOGS_MEASURE_MEMORY` | on | The process's peak memory (`memory_peak_mb`) on the last line of each batch the agent buffers. |

Propose a setting only when the user wants what it gives; say what it costs.
