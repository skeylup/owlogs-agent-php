---
name: owlogs-setup
description: 'ACTIVATE when the user asks to set up, configure, onboard, review or re-run the setup of Owlogs in this Laravel project: "use the owlogs-setup skill", "set up owlogs", "configure owlogs", "configure the owlogs agent", "add owlogs logs to my workflows", "redo the owlogs setup for billing", or right after skeylup/owlogs-agent-php was installed. Runs a guided setup, one phase at a time, that asks before every change: workflow map, automatic collection, users, noise and privacy, decision logs (each kind shown with examples from this codebase, each line approved by the user), measures, and a final check on a real trace. Do NOT activate to add one log line in passing (owlogs-agent covers that) nor to investigate production logs (owlogs-mcp covers that).'
license: MIT
metadata:
  author: skeylup
  homepage: https://www.owlogs.com
---

# Owlogs setup: guided, one phase at a time

You are setting up `skeylup/owlogs-agent-php` in this Laravel project **with** the user, not for them.

**The goal is not more logs.** It is that any trace (one request, job or command, and everything it triggers) reads as a complete story: what happened, and **why each decision was taken**, without opening the code. The agent already records the skeleton of every trace on its own; you add only the decisions it cannot see.

## Ground rules: they hold in every phase

1. **Nothing changes without a yes.** Before any edit (code, `config/owlogs.php`, `.env`, `docs/owlogs.md`), show the exact change and ask. Use your question tool when you have one (`AskUserQuestion` in Claude Code: one question per proposal, or a multi-select for a batch); otherwise a numbered list, and wait for an answer such as "1 yes, 2 no, 3 change the level". "Continue" moves to the next step; it is never a yes for edits nobody showed.
2. **Decision logs only.** Propose a line only when it records a decision or an outcome the automatic collection cannot see ([references/catalogue.md](references/catalogue.md)). The test: *without this line, can someone reading the trace still tell why the workflow ended the way it did?* If yes, do not propose it.
3. **Evidence.** Every finding and every proposal cites `path:line` of this repository and quotes the code (at most 8 lines). Never invent a file, a class or a line.
4. **Small batches.** At most 5 proposals at a time, and at most 5 new log lines per workflow unless the user asks for more.
5. **Insert, never refactor.** Add lines. When a line cannot exist without a tiny change (keeping a return value in a variable, a `continue`), show it apart as a **minimal edit**, with its diff. Never rename, move, reformat or "improve" code, never change the project's existing log lines (point out a problem in one instead), never edit `vendor/`.
6. **Privacy first.** No secrets, no raw payloads, no more personal data than the line's purpose needs (see [references/noise-and-privacy.md](references/noise-and-privacy.md)).
7. **Project memory.** Read `docs/owlogs.md` before anything else ([references/project-memory.md](references/project-memory.md)). Write the decisions of each phase there, the refused ones included, and never propose a refused item again unless the user asks. Write nothing in `CLAUDE.md`, `AGENTS.md` or other AI tool files.
8. **One phase at a time.** End each phase with a short summary (done, refused, skipped) and ask before the next one. The user may skip a phase, stop, or run a single one again ("redo phase 4 for invoices").
9. **Commands.** Reading commands are fine (`php artisan route:list --json`, `php artisan about`, `composer show`). Ask before any command that writes, migrates, sends logs or calls a network.

## Before you start

Check, without changing anything:

- `composer.json` requires `skeylup/owlogs-agent-php` (or its former name `skeylup/owlogs-agent`: same namespace, config and variables). If not, stop: the user installs it from the Owlogs setup page (`composer require skeylup/owlogs-agent-php`, then `php artisan owlogs:install --key=...`).
- `OWLOGS_API_KEY` is set in `.env` (check that the line exists; never print its value). With no `.env` (a fresh checkout), look at `.env.example`, say you cannot confirm the key, and go on.
- The level of the `owlogs` channel: the `owlogs` channel of `config/logging.php` when the app declares one, otherwise `LOG_LEVEL`. Ask which level production uses: above `debug`, the debug lines (`route.matched`, `model.created`, `model.updated`, `livewire.call`, `graphql.operation`) are not sent, and the skeleton of every trace is thinner.
- Whether `config/owlogs.php` is published. If not, the defaults are in `vendor/skeylup/owlogs-agent-php/config/owlogs.php`: on/off toggles go in `.env` (`OWLOGS_AUTO_*`), but lists (`ignored_events`, `model_changes_models`, `redaction`, `sampling.traces`) need the file, published with `php artisan vendor:publish --tag=owlogs-agent-config` (ask first).
- The Laravel version, and the packages that change the plan: Livewire, Filament, Inertia, Lighthouse, Horizon, Octane, Sanctum or Passport, an impersonation or a tenancy package.
- **The project's own logging**: count the `Log::` calls in `app/` and read a sample. Note their message style (`'[billing.access_denied] text'`, `'billing.access_denied'`, plain sentences), their levels, and what they already cover. If the project has a consistent style, new lines follow it: ask once, and write the answer in `docs/owlogs.md`.
- Whether an Owlogs MCP server is connected (tools such as `who-am-i-tool`, `search-logs-tool`). With it, phases 0, 3, 5 and 6 use real traffic; without it, they rely on the code only. Say which mode you are in.

Then tell the user the plan in a few lines (the phases below, what you found above) and ask to start.

## Phase 0: map the workflows

1. Read `docs/owlogs.md` if it exists: its workflows, conventions and refused proposals.
2. Inventory the entry points: routes (`php artisan route:list --except-vendor --json`, or `routes/*.php`), controllers, Livewire components and their public actions, Filament actions, jobs, commands and the schedule (`routes/console.php`, `app/Console/Kernel.php`), listeners and observers, notifications, webhooks (routes or controllers named after a provider: `stripe`, `webhook`, `callback`).
   A route defined by a package (Cashier's `stripe/webhook`, Fortify's routes) has no `path:line` in the app: cite the package's route and the place where the app hooks into it (a listener, a config entry, a CSRF exception).
3. Group them into **workflows** with business names ("Checkout", "Invoice run", "Stripe webhook"). A workflow follows its calls: controller → action or service → events → listeners → jobs.
4. Rank them: money, data loss and user-facing outcomes first; then traffic and errors when MCP is connected (`traffic-overview-tool`, `get-route-overview-tool`, `list-recent-errors-tool`).
5. Show at most 15 in a table: workflow, entry points (`path:line`), what it does in one line, async parts, external calls, risk.

Ask: which workflows to cover, in which order (suggest the top 5). With the answer, propose to create `docs/owlogs.md` with this map.

## Phase 1: what the agent collects on its own

Read [references/auto-collection.md](references/auto-collection.md), the project's `config/owlogs.php` (or the vendor one) and the `OWLOGS_*` lines of `.env`.

1. Show what is on, grouped (HTTP, jobs, auth, mail and notifications, database, models and events, framework integrations), with what each produces in a trace, and what is off.
2. Propose only the changes this project needs, each with its reason from the code. Typical ones:
   - Scheduled tasks exist: turn on `OWLOGS_AUTO_SCHEDULE` (it logs only failures).
   - `model_changes` covers every model: restrict `model_changes_models` to the domain models of the chosen workflows.
   - `event.dispatched` fires for every application event: add the high-volume or purely technical ones to `ignored_events`.
   - Infrastructure jobs from packages crowd the traces: add their namespace to `ignored_jobs`.
3. Never turn on the noisy ones (`db_transaction`, `cache_hit`, `cache_miss`, `migration`) without a concrete reason from the user.

## Phase 2: users

Follow [references/users.md](references/users.md): who did what must be readable in every trace, with no more personal data than needed.

1. `User` implements `HasLogContext`? If it does, review what it returns (personal data, secrets, nested models). If not, propose `toLogContext()` (id, role, plan, tenant: stable keys, no secrets) and `getLogContextLabel()`. The label is shown in the Owlogs UI: ask whether it may hold a name or an email, or only an id.
2. Other guards (`config/auth.php`): say which ones the agent resolves and which it misses.
3. Impersonation: if the app has it, propose the two boundary logs and the impersonator in the context.
4. Tenancy: if the app has tenants, the tenant goes in `toLogContext()` and in the context of tenant-scoped logs.
5. Tell the user that `auth.*` lines carry the user's email in their message; turning off those toggles is the only way to drop it.
6. Listeners of the app that log what the agent already logs (a custom login logger next to `auth.login`): point out the duplicate and ask which one to keep.

## Phase 3: noise and privacy

Follow [references/noise-and-privacy.md](references/noise-and-privacy.md).

1. **Noise**: health checks, polling endpoints, monitoring routes, internal jobs and events. With MCP, `top-messages-tool` and `traffic-overview-tool` show what is loud today. Propose `ignored_uris`, `ignored_events`, `ignored_jobs` or a sampling rate, each with its volume or its reason. A loud path or job of a workflow chosen in phase 0 is never ignored; a `sampling.traces` rate on it is possible, only if the user asks for it after seeing its volume.
2. **Privacy**: look for sensitive fields in form requests, `$fillable`, casts and migrations (health, identity, bank, location data). Propose `redaction.key_patterns` and `value_regexes` for those not covered yet, and say what the defaults already mask.

## Phase 4: decision logs (the heart of the setup)

Read [references/catalogue.md](references/catalogue.md) first. Then, for **one workflow at a time**, in the order agreed in phase 0:

1. **Read it end to end**, following the calls into services, events, listeners and jobs.
2. **Write the trace as it looks today**: the lines the agent writes on its own (`route.matched`, `model.updated`, `event.dispatched`, `job.started`...) **and the `Log::` lines already in the code**, in order, leaving out the debug lines if production does not send them. This is the skeleton you complete, never duplicate.
3. **Find the blind spots**: each place where the outcome depends on a decision the trace cannot show (a refusal, a branch, a state change, an external result, a skip, a fallback, a swallowed exception...).
4. **Show the catalogue for this workflow**: every type of the catalogue, each with what you found in this workflow (`path:line` and a quoted excerpt), "already covered" (with the existing line's `path:line`) or "none here". The user sees all the possible kinds, applied to their own code. Also list what you considered and did not propose, with the reason in a few words.
5. **Propose the lines**, at most 5 at a time. For each: the type, `path:line`, the excerpt, the exact code to insert, the message, the level, the context keys, and the question it answers in the trace. Ask yes, no or change, for each one.
6. **Apply** the accepted ones exactly as shown. Record the refused ones in `docs/owlogs.md` with the user's reason.
7. **Show the trace after**: the same skeleton with the new lines in place, as the user will read it.

Line rules (details and examples in the catalogue):

- Message: the project's style when it has one (see "Before you start"), otherwise a stable `domain.event` name in snake case (`checkout.payment_declined`); never with values inside: the values go in the context, so Owlogs can group and count the line.
- `reason`: a value from a closed list (an enum or constants), never free text.
- Context: ids and `HasLogContext` models, the few values the decision used, never a whole payload.
- Level: `info` for a normal decision or outcome, `warning` for a refusal, a fallback or a degraded path, `error` for a failure someone must act on (pass `'exception' => $e`).

## Phase 5: measures

Follow [references/measures.md](references/measures.md). Measures answer "where did the time go?" without adding log lines.

1. Candidates: external calls the agent does not time (SDKs, storage, AI APIs), heavy units (PDF, export, import, report), hot paths the user worries about. With MCP: `analyze-measures-tool`, `list-slow-traces-tool`, `analyze-route-performance-tool`.
2. Propose `Measure::track()` around each, with a stable `vendor.action` label; at most 5 at a time.
3. Say what the settings would add (`OWLOGS_MEASURE_DB` for query spans and N+1, best tried in staging first), and propose them only if the user wants.

## Phase 6: check on a real trace

1. Run `php -l` on every changed PHP file, then ask to run the tests that cover them.
2. Ask the user to run one of the covered workflows (a click, a command, a job), or propose a command that triggers it.
3. With MCP: find the trace (`search-logs-tool` with `mode: "simple"`, `period: "15m"` and one of the new messages), then read it back with `get-trace-timeline-tool` or `summarize-trace-narrative-tool`. Without MCP: read `storage/logs/` or the Owlogs page of the trace.
4. Tell the story the trace tells, step by step, and check: every new line appears once, its context has the expected keys, no personal data or secret leaks, nothing duplicates an automatic line.
5. If nothing arrives: `php artisan owlogs:doctor`, and a queue worker running.

## Finish

Update `docs/owlogs.md`, then give the user:

1. The files changed, grouped by workflow.
2. The `.env` and config changes.
3. The models now implementing `HasLogContext`.
4. The refused proposals and the skipped workflows, kept in `docs/owlogs.md`.
5. What to do next: the workflows left, and that `owlogs-agent` keeps these rules when the AI adds code later.
