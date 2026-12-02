# Image Generation with Exact Per-Generation Billing

> **Status**: implemented — all 7 phases done and deployed (2026-12-02).
>
> **Sources**: assessment brief (`https://pixelforge.promptedit.dev/assessment`), Pixelforge API reference (`https://pixelforge.promptedit.dev/docs`, read 2026-12-01).

## TLDR

- **What**: A Laravel + Vue + Inertia app where signed-in users generate images through the Pixelforge API (asynchronous, token-priced), see an upfront price, and get a history with live status, estimated cost, actual cost, and the image.
- **Why**: Take-home assessment for PromptEdit. Graded on, in order: correct money (exact cost, never charged twice, failures free), robustness against provider misbehavior (429/503, failed generations, duplicate and out-of-order webhooks), clear UX, readable code.
- **Scope**: app scaffold (official Laravel Vue starter kit), generate page with price preview, pricing engine (provider cost + 25% markup), queued submission to Pixelforge, signed + idempotent webhook endpoint, polling fallback, history page with live status, public deployment; then the two stretch goals — admin report reconciled with Pixelforge, and credit balances.
- **Out of scope**: real payments, storing image files after Pixelforge's URLs expire, teams/sharing, a public JSON API, cancelling / editing / re-running a generation, websockets, ETA display.

## Assumptions

Defaults taken without asking. Approving the spec approves them; overrule any of them first.

- **Scaffold**: official Laravel Vue starter kit (TypeScript, Tailwind, shadcn-vue, Pest, Wayfinder) with its built-in auth. No Composer or npm dependencies beyond the kit.
- **Registration is open and email verification is off** (`auth` middleware only), so reviewers can sign up without a mail service.
- **Account deletion is removed** from the starter kit's settings. Generations and ledger rows are financial records the admin report must keep matching against Pixelforge, so their foreign keys restrict deletion.
- **Images**: Pixelforge's signed URL is shown as is; after `image_url_expires_at` the card shows an "image expired" placeholder.
- **Admins** are marked by `users.is_admin`, set with an artisan command (`app:make-admin {email}`). There is no admin UI for it.
- **Balances**: new users start at `$0`; "Buy credits" adds one fixed `$5.00` pack per click (amount in config).
- **Display rounding**: amounts the user pays (estimates, charges) are rounded **up** to 4 decimals, balances are rounded **down**, so the UI never understates a cost or overstates what is available. The exact 9-decimal value is in the element's `title`.
- **New directories** not in the root conventions table: `app/Services/Pixelforge/` (HTTP client, DTOs, pricing table) and `app/Support/Money.php`.
- **Ask First areas this spec touches**: a webhook route outside the `web` middleware group, a scheduled command, the queue driver, `.env.example` entries, `users.is_admin`, removal of account deletion, deployment to Laravel Cloud, and two changes to the shared Inertia props: `auth.user` becomes an explicit array instead of the starter kit's whole model (Phase 1), and `auth.can.viewAdminReport` is added (Phase 6) so the sidebar can show the report link to admins. The balance is **not** shared — it is passed as a page prop.

---

## Problem Statement

Pixelforge behaves like a real AI provider: results arrive asynchronously, the price is never returned and must be derived from token usage that is only partly known in advance, and the API rate-limits, overloads, fails accepted jobs, and delivers webhooks twice or out of order. The app must give users a trustworthy price before they commit, charge exactly provider cost + 25% exactly once after success, charge nothing on failure, and stay correct through every one of those misbehaviors — while making it obvious to the user what is happening.

## Proposed Solution

```
Generate page ──POST /generations──▶ StoreGenerationRequest ─▶ CreateGeneration (Action)
                                                                 ├─ row: status=queued, estimate, uuid
                                                                 └─ dispatch SubmitGeneration (Job)
SubmitGeneration ──POST /v1/generations (Idempotency-Key = uuid)──▶ Pixelforge
   ├─ 202 → provider object ───────────────────────────────────────────────┐
   ├─ no free slot / 429 / 503 → release and retry                         │
   └─ permanent error / deadline or retries exhausted → give up            │
      (fail — or keep queued and confirm, if a create call got no answer)  │
                                                                            │
Pixelforge ──POST /webhooks/pixelforge──▶ verify HMAC ─▶ dedupe by event id ┤
Scheduler ──GET /v1/generations/{id} for stale rows────────────────────────┤
                                                                            ▼
                                                    ApplyGenerationUpdate (Action)
                                                    one transaction, row lock, forward-only
History page ◀── Inertia partial reload while anything is in flight
```

Three ideas carry the design:

1. **One writer for provider state.** The create response, webhooks, and the polling fallback each hand a full provider generation object to `ApplyGenerationUpdate`, which locks the row and only ever moves a generation forward.
2. **Money is computed in one place, from stored inputs.** A pure `PricingCalculator` turns tokens + rates into nanodollars; the estimate and the actual cost use the same code. All formatting happens on the server.
3. **Idempotency at every boundary.** Our UUID on the create call, a unique index on webhook event ids, and a unique index that allows one charge per generation.

### Design Decisions

| Decision | Rationale | Alternative rejected |
|----------|-----------|----------------------|
| Both stretch goals (admin report, balances) are in this spec as the last two phases, and the data model uses a charge ledger from the start (answered 2026-12-01) | The ledger is cheap now and avoids a schema rewrite; each stretch phase can still be dropped if time runs out | Required part only, with a bare `cost` column and a separate spec for the stretch goals |
| All money — provider cost and user charge — is stored and charged exactly in integer nanodollars; rounding happens only for display, 4 decimals (answered 2026-12-01) | One unit and one formula; provider cost equals `GET /v1/usage` digit for digit and profit is exactly 25%; no rounding rule to defend | Rounding each charge up to a whole cent (markup drifts from 25% to ~79% on cheap generations); rounding up to 1/100 cent (second rounding rule, two precisions in the database) |
| The estimate is the worst case — text tokens +15%, maximum reasoning tokens for the quality — shown as "up to $X" with the minimum as a secondary "usually from $Y" line; only the maximum is stored (answered 2026-12-01) | The actual cost is never above what the user saw; the same number is checked and held against the balance. Hold-the-maximum-then-settle is the documented practice for prepaid variable-cost services (OpenRouter, Poe, Stripe authorize-and-capture); the "up to" wording is our own choice | Midpoint "≈ $X" (actual is higher about half the time; balance check would still need the maximum); range only (two stored values, same balance rule); fixed price per size/quality (most common in the industry, but the brief requires cost + 25% with a separate actual) |
| When Pixelforge has no capacity the generation waits as `queued` in our own queue (answered 2026-12-01). **Slot wait** is not an error: we count our own in-flight generations and do not call the provider while 3 are running; a provider `concurrency_limit_exceeded` is retried with growing pauses (5 s, 10 s, 20 s… capped at 60 s, never below `Retry-After`); deadline 3 minutes from creation. **Transient errors** (`503 overloaded`, `rate_limit_exceeded`, network, 5xx): at most 3 retries with growing backoff, never below `Retry-After`. **Permanent errors** (`daily_limit_exceeded`, `content_policy_violation`, `invalid_api_key`, `422`): no more retries. In all three cases the job "gives up": the generation is failed at once — free, hold released, its own user-facing message — unless an earlier create call ended without an answer, in which case it is confirmed first (see the next row). **Per-user cap**: at most 3 unfinished generations; a 4th is rejected as a validation error on the form. While waiting, the history shows "waiting for a free slot" and roughly how many generations are ahead | Three slots pass 6–9 generations a minute, so contention is routine and must not look like a failure. 3 minutes covers three back-to-back slow generations (60–90 s each). Services bound queues by depth more often than by time (Midjourney, Leonardo); interactive SDKs default to 2–3 retries (OpenAI, Anthropic, AWS). The deadline and the error counter are tracked separately, because a released Laravel job still counts as an attempt | Fail fast after a few seconds (constant false failures with several users); call the provider synchronously and reject on the form (breaks the "external work in a job" rule); a 10-minute deadline with 5 retries (longer than any realistic queue here, above SDK norms) |
| Deploy to Laravel Cloud: Postgres, `database` queue driver, one worker, scheduler on, hibernation off; tests run on SQLite (answered 2026-12-01 — account created) | The host the brief suggests; no extra services; Postgres gives real row locks. Hibernation is off because wake-up time may exceed Pixelforge's 10-second webhook timeout | Forge + VPS (manual server setup); Railway / Render / Fly (manual worker and scheduler config); Redis queue (extra service for a tiny workload) |
| A generation is never failed while its create outcome is unknown (answered 2026-12-01). When the job gives up but `create_outcome_unknown` is set, the generation stays `queued` with its hold, shown as "Confirming with Pixelforge…", until reconcile pass 2 finds it at Pixelforge or proves with a complete scan that it was never created; only then is it failed and the hold released. There is no time limit on confirming | "You were not charged" is only ever said when it is true; `failed` does not turn into `succeeded` in front of the user; funds stay reserved while a bill may still arrive, so the balance cannot be spent twice. The wait is normally 1–2 minutes and lasts longer only while Pixelforge's list endpoint is down — when new generations could not be created anyway | Failing at the deadline and letting a later provider result override it (user told "not charged", then charged; balance below zero); failing but keeping the hold (still shows `failed` → `succeeded`); a 30-minute cap on confirming (brings the same problem back in the rare case) |
| A failure decided by **our app** (deadline, retries exhausted, poll timeout) can be overridden by a later provider object for the same generation; a failure reported by **Pixelforge** is final | If a create call times out, Pixelforge may still have created — and will bill — the generation. Honoring its later result keeps our cost records equal to `GET /v1/usage` | Treating every `failed` as final (a silently billed generation the report can never explain) |
| The price preview is computed on the server and fetched by an Inertia partial reload | One implementation of the pricing formula; no money arithmetic in JavaScript | Sending the pricing table to the browser and duplicating the formula in TypeScript |
| Every call to Pixelforge runs in a queued job or a scheduled command, never in a web request: pricing and usage are synced on a schedule into the cache and a table, and pages only read those copies | The backend guide requires external work off the request path; pages stay fast and keep working when Pixelforge is down | Fetching pricing on page load with a cache, and `GET /v1/usage` in a deferred Inertia prop (both still call the provider from a web request) |
| Webhooks are processed inline — verify, insert event, apply — in one transaction | No external calls, so it finishes far inside the 10-second limit; if applying fails the event insert rolls back and Pixelforge retries | A queued job per event (more moving parts, nothing gained) |

## User Stories

- **A user** wants to **see what a generation will cost before submitting** so that they can decide whether to run it.
  - **AC-1**: Given a signed-in user on the generate page, when they change the prompt, size, quality, or reference images, then the page shows "up to $X" equal to the worst-case charge for those inputs at current rates, and a lower "usually from $Y".
  - **AC-2**: Given valid input, when the user submits, then a generation is stored as `queued` with that worst-case estimate, a submission job is queued, and the user lands on the history page.

- **A user** wants to **pay exactly what a generation cost** so that they can trust the bill.
  - **AC-3**: Given a `queued` or `processing` generation, when Pixelforge reports it succeeded, then its actual cost is the provider cost computed from the reported usage and the generation's rates, plus 25%, and exactly one charge for that amount exists.
  - **AC-4**: Given a generation that fails for any reason, then its actual cost is `$0`, no charge exists, and a user-facing failure message is stored.

- **A user** wants **their history to reflect reality even when Pixelforge misbehaves** so that they never see a wrong status or a wrong bill.
  - **AC-5**: Given a webhook event that was already processed, when it is delivered again, then the response is 2xx and no status, cost, or charge changes.
  - **AC-6**: Given a `succeeded` or provider-`failed` generation, when an older event (for example `generation.processing`) arrives, then the generation does not change.
  - **AC-7**: Given a request whose signature is missing, wrong, or carries a timestamp more than 5 minutes away from now (past or future), when it reaches the webhook endpoint, then it is rejected with `400` and nothing is stored.
  - **AC-8**: Given a generation whose webhooks never arrived, when the scheduled reconciliation runs, then the generation reaches the status and cost Pixelforge reports.

- **A user** wants to **watch their generations progress** so that they know what is happening without reloading.
  - **AC-9**: Given a user with generations, when they open the history, then they see only their own, newest first, each with status, estimated cost, actual cost (once final), and the image; a queued generation says why it is waiting and a failed one shows its failure message; and statuses update without a manual reload while any generation is unfinished.
  - **AC-10**: Given a succeeded generation whose image URL has expired, then the history shows an "image expired" placeholder instead of a broken image.

- **A user** wants **the app to cope when the provider is busy** so that a traffic spike does not turn into errors.
  - **AC-11**: Given no free provider slot or a transient provider error, when the submission job runs, then the generation stays `queued` and is retried; if it is still not accepted after 3 minutes or 3 transient-error retries, and every create call got a definite answer, it becomes `failed`, costs nothing, and stores the "busy" failure message.
  - **AC-18**: Given a generation the submission job gave up on while a create call had ended without an answer, then it stays `queued` and unfinished; when reconciliation finds it at Pixelforge it continues to the status and cost Pixelforge reports, and when a complete scan proves it was never created it becomes `failed`, costs nothing, and stores the failure message of the reason the job gave up.
  - **AC-12**: Given a user with 3 unfinished generations, when they submit a 4th, then it is rejected with a validation message and nothing is created.

- **An operator** wants to **see spend, cost, and profit per day and per user** so that they can check the business and reconcile with Pixelforge.
  - **AC-13**: Given an admin, when they open the report for a date range, then each UTC day and user shows credit spend, provider cost, and profit, with daily and overall totals, counting succeeded generations on the UTC day they completed.
  - **AC-14**: Given the report, then each day shows Pixelforge's own `cost_usd` (synced from `GET /v1/usage`) next to ours, flags any day where they differ — as "awaiting sync" when one of our generations for that day completed after the last sync, as a mismatch otherwise — and says when the provider data was last synced.

- **A user** wants to **keep a credit balance** so that they can only spend what they have.
  - **AC-15**: Given a signed-in user, when they press "Buy credits", then their balance grows by exactly `$5.00`; the same submission delivered again (same `purchase_id`) adds nothing.
  - **AC-16**: Given a user whose available balance is lower than the worst-case estimate, when they submit, then it is rejected with a validation message and nothing is created.
  - **AC-17**: Given an accepted submission, then the estimate is held from the available balance; on success the hold is released and the actual cost charged; on failure the hold is released and nothing is charged.

## Data Models

### Generation → `generations`

| Column | Type | Constraints |
|--------|------|-------------|
| `id` | bigint | PK |
| `uuid` | uuid | unique; route key, `Idempotency-Key`, `metadata.generation_id` |
| `user_id` | FK → `users` | indexed, `restrictOnDelete` |
| `provider_id` | string | nullable, unique (`gen_…`) |
| `status` | string | `GenerationStatus` enum, indexed |
| `prompt` | text | |
| `size` | string | `GenerationSize` enum |
| `quality` | string | `GenerationQuality` enum |
| `reference_images` | json | array of URLs, default `[]` |
| `markup_bps` | unsigned smallint | copied from config at creation |
| `estimated_charge_nano` | unsigned bigint | worst-case user charge |
| `rates` | json | nullable; the provider's `rates` object, stored as received |
| `input_text_tokens`, `input_image_tokens`, `output_tokens`, `reasoning_tokens` | unsigned int | nullable until succeeded |
| `provider_cost_nano` | unsigned bigint | nullable; set on success, `0` on failure |
| `charge_nano` | unsigned bigint | nullable; set on success, `0` on failure |
| `image_url` | text | nullable |
| `image_url_expires_at` | timestamp | nullable |
| `failure_source` | string | nullable; `FailureSource` enum: `provider`, `app` |
| `error_code` | string | nullable |
| `error_message` | string | nullable; user-facing |
| `submit_errors` | unsigned tinyint | default 0; transient submit errors so far |
| `create_outcome_unknown` | boolean | default `false`; written and committed as `true` **before** every create call, and put back to its earlier value only by a definite rejection of that call. While it is `true` and no `provider_id` is known, Pixelforge may hold a generation we have not seen |
| `confirming_since` | timestamp | nullable; the job gave up while `create_outcome_unknown` was set — no more create calls are made and reconcile pass 2 decides the outcome. The reason is kept in `error_code` / `error_message` until then |
| `last_submit_at` | timestamp | nullable; last create call |
| `accepted_at` | timestamp | nullable; Pixelforge returned 202 |
| `started_at`, `completed_at` | timestamp | nullable; provider values, or now for app failures |
| `created_at`, `updated_at` | timestamp | |

Indexes: `(user_id, id)` for history, `(status, updated_at)` and `create_outcome_unknown` for reconciliation, `completed_at` for the report.

Postgres has no unsigned types, so "unsigned" is enforced by CHECK constraints (`>= 0`) on `estimated_charge_nano`, `provider_cost_nano`, `charge_nano`, and the four token columns, added with raw statements on Postgres only (SQLite cannot add a constraint to an existing table).

Enums: `GenerationStatus` (`queued`, `processing`, `succeeded`, `failed`; `isFinal()`), `GenerationSize` (`1024x1024`, `1536x1024`, `1024x1536`), `GenerationQuality` (`low`, `medium`, `high`), `FailureSource`.

### CreditEntry → `credit_entries` (append-only ledger)

| Column | Type | Constraints |
|--------|------|-------------|
| `id` | bigint | PK |
| `user_id` | FK → `users` | indexed, `restrictOnDelete` |
| `generation_id` | FK → `generations` | nullable, `restrictOnDelete` |
| `type` | string | `CreditEntryType` enum: `purchase`, `hold`, `release`, `charge`, `adjustment` |
| `amount_nano` | bigint | signed: `purchase` / `release` positive, `hold` / `charge` negative, `adjustment` either |
| `idempotency_key` | uuid | nullable, unique; the `purchase_id` of a purchase (Phase 7) |
| `note` | string | nullable; the reason, required for an `adjustment` |
| `created_at` | timestamp | |

Unique `(generation_id, type)` — at most one hold, one release, and one charge per generation; purchases have a null `generation_id` and are limited by `idempotency_key` instead. **Balance** = `SUM(amount_nano)` for the user; there is no cached balance column. Postgres returns that sum as a numeric string; it is turned into an integer in one place, `Money`.

Rows are never updated or deleted, and that is enforced, not only promised: the `CreditEntry` model throws on `updating` and `deleting`. The sign of `amount_nano` per `type` is a CHECK constraint on Postgres and is also asserted in the model's `creating` hook, so the SQLite test suite covers it.

Phases 1–5 write only `charge` rows. Phase 7 adds `purchase`, `hold`, `release`.

### WebhookEvent → `webhook_events`

| Column | Type | Constraints |
|--------|------|-------------|
| `id` | bigint | PK |
| `event_id` | string | unique (`evt_…`) |
| `type` | string | |
| `provider_generation_id` | string | nullable, indexed |
| `payload` | json | the verified body |
| `created_at` | timestamp | when received |

Only signature-verified events are stored.

### ProviderUsageDay → `provider_usage_days` (Phase 6)

| Column | Type | Constraints |
|--------|------|-------------|
| `date` | date | PK (UTC day) |
| `generations` | unsigned int | |
| `input_text_tokens`, `input_image_tokens`, `output_tokens`, `reasoning_tokens` | unsigned bigint | |
| `cost_nano` | unsigned bigint | parsed from `cost_usd` |
| `synced_at` | timestamp | |

A local copy of `GET /v1/usage` for the production key, upserted by a scheduled command. It is a cache of the provider's numbers, never an input to our own cost records.

### User → `users` (Phase 6)

| Column | Type | Constraints |
|--------|------|-------------|
| `is_admin` | boolean | default `false`; not fillable, cast to bool |

## Money Model

- **Unit**: integer nanodollars (1 USD = 1 000 000 000). A `Money` value object wraps the integer and is the only place that formats or parses amounts.
- **Rates**: a rate string such as `"12.50"` (USD per 1M tokens) is parsed digit by digit into nanodollars per token (`12500`) — never through a float. A rate with more than 3 decimals would not be a whole number of nanodollars per token; the parser throws rather than round. To fail early, `pixelforge:refresh-pricing` parses every rate before storing: a pricing response with an unsupported rate is not stored and is logged as critical, the previous copy ages out, and submissions stop with "price unavailable" — so no generation is created at rates we cannot bill exactly (see Risks for the remaining window).
- **Provider cost** = Σ `tokens[type] × nano_per_token[type]` over the four token types. Matches the docs' worked example (`0.373875000`).
- **User charge** = `ceil(provider_cost × (10000 + markup_bps) / 10000)` in integer math. At current rates the division is exact.
- **Worst-case estimate**: text tokens `ceil(base × (10000 + variance_bps) / 10000)` where `base = ceil(chars / 4)`, reasoning tokens at the quality's maximum, output and reference-image tokens exact. Characters are Unicode code points (`mb_strlen`). The "usually from" figure uses `floor(base × (10000 − variance_bps) / 10000)` and the reasoning minimum. `text_token_variance` (`0.15`) is converted once to basis points (`1500`) when pricing is stored, and all token arithmetic is integer: in floats `20 × 1.15` is `23.000000000000004`, which `ceil` would turn into 24.
- **Pricing source**: a scheduled command fetches `GET /v1/pricing` every 5 minutes and stores it in the cache with its fetch time; web requests only read that copy. With no copy, or one older than 10 minutes (two missed refreshes), the generate page shows "price unavailable" and submission is rejected.
- **Actual cost**: computed once, on the transition to `succeeded`, from the `usage` and `rates` of the provider object that caused it. `rates` are fixed by Pixelforge at creation, so later price changes do not affect it. A missing or null token field in the `usage` of a succeeded object is an error, never a zero, and `total_tokens` must equal the sum of the four fields; otherwise `ApplyGenerationUpdate` throws and logs a critical error, exactly as for a rate it cannot parse. When the `rates` returned at acceptance differ from the cached rates the estimate was made with, a warning is logged (the charge may exceed the estimate).
- **Day attribution**: provider cost belongs to the UTC date of `completed_at`, the rule `GET /v1/usage` uses. The app timezone stays UTC.
- **To the browser**: amounts are sent as formatted strings plus an exact 9-decimal string; no numeric money ever reaches JavaScript.

## Generation Lifecycle

`ApplyGenerationUpdate::handle(Generation, ProviderGeneration)` — inside a transaction with the generation row locked:

| Current state | Provider object status | Result | Side effects |
|---------------|------------------------|--------|--------------|
| `queued` | `queued` | `queued` | store `provider_id`, `rates`, `accepted_at` if missing |
| `queued` | `processing` | `processing` | as above + `started_at` |
| `queued` / `processing` | `succeeded` | `succeeded` | usage, image URL + expiry, `completed_at`, `provider_cost_nano`, `charge_nano`; insert `charge` entry (Phase 7: release the hold) |
| `queued` / `processing` | `failed` | `failed` | `failure_source = provider`, error, costs `0` (Phase 7: release the hold) |
| `processing` | `queued` / `processing` | unchanged | — |
| `succeeded`, or `failed` by provider | anything | unchanged | — |
| `failed` by app | `queued` / `processing` | that status | clear the failure; store provider fields (Phase 7: the released hold is not re-created — see Risks) |
| `failed` by app | `succeeded` / `failed` | that status | as the matching row above |

`FailGeneration::handle(Generation, code, message)` — same lock; does nothing if the generation is already final; otherwise `failed`, `failure_source = app`, costs `0`, `completed_at = now` (Phase 7: release the hold).

Every applied provider object also clears `create_outcome_unknown`, `confirming_since`, and the reason kept with it.

**Giving up** is the only way the job or the reconcile command ends an unaccepted generation, `giveUp(code, message)`. It decides from the row as it is **now**, not as the caller last saw it: it locks the row, re-reads it, and does nothing when the generation is final, has a `provider_id`, or is already confirming (the existing reason is kept). A webhook that arrives while the job is handling a rejection therefore wins — the generation it accepted is not failed and keeps its hold. Otherwise: if `create_outcome_unknown` is `false`, it is `FailGeneration`; if it is `true`, the generation stays `queued`, `confirming_since = now`, the code and message are stored, and nothing is released — pass 2 will either find the generation or fail it with that stored reason. The app-failed rows of the table above therefore remain only as a backstop (a `404` in pass 1, an unexpected path), not as the normal route.

**Releasing a hold (Phase 7)** is one shared step, used by every row above: inside the same transaction, insert a `release` entry only if the generation has a `hold` entry and no `release` entry yet. Its amount is exactly the hold's amount with the opposite sign — read from the hold row, never recomputed — so hold + release is always zero. A generation that our app failed and Pixelforge later completed therefore keeps its single earlier release and still gets its single charge.

A provider object is accepted for a generation only if `metadata.generation_id` equals the row's `uuid` and, when the row already has a `provider_id`, the ids match. A mismatch is logged as critical: it would mean a second provider generation for one of ours.

A `succeeded` object for a generation that is already `succeeded` changes nothing, but if its `usage` differs from the stored token counts a critical error is logged — the provider has reported two different bills for one generation.

## Routes & Page Contracts

| Method | URI | Route name | Controller@action | Authorization | Response |
|--------|-----|------------|-------------------|---------------|----------|
| GET | `/generations` | `generations.index` | `Generation\GenerationController@index` | `viewAny` | Inertia `generations/Index` |
| GET | `/generations/create` | `generations.create` | `Generation\GenerationController@create` | `create` | Inertia `generations/Create` |
| POST | `/generations` | `generations.store` | `Generation\GenerationController@store` | `create` | redirect → `generations.index` + flash |
| POST | `/webhooks/pixelforge` | `webhooks.pixelforge` | `Webhook\PixelforgeWebhookController` (invokable) | signature | `204`, or `400` |
| GET | `/admin/report` | `admin.report.index` | `Admin\ReportController@index` | `view-admin-report` | Inertia `admin/report/Index` |
| POST | `/credits` | `credits.store` | `Credit\CreditPurchaseController@store` | signed-in user | redirect back + flash |

- All routes except the webhook are in the `web` group behind `auth`. The webhook route is registered outside `web` (no session, no CSRF). `/` and the starter kit's dashboard redirect to `generations.create`.
- The webhook answers `204` for a valid signature in every case — processed, duplicate, `ping`, unknown type, unknown generation — so Pixelforge only retries real failures.
- The webhook is three thin pieces. The `VerifyPixelforgeSignature` route middleware checks the signature against the raw body before anything decodes it — HMAC-SHA256 of `<t>.<raw body>`, compared with `hash_equals`, rejected when `abs(now − t) > 300` — and answers `400` itself. The invokable controller passes the decoded event to the `HandlePixelforgeEvent` Action (`app/Actions/Webhook/`). The Action, in one transaction, records the event with `insertOrIgnore` on `event_id` and, only when a row was actually inserted, routes it to `ApplyGenerationUpdate`. A duplicate is therefore "zero rows inserted", never a caught unique-violation exception — on Postgres that exception would abort the transaction and turn a duplicate into a `500`. Two copies arriving at the same moment are safe: the second insert waits for the first transaction and then inserts nothing.

### Page `generations/Create` props

```ts
{
  options: {
    sizes: string[]          // '1024x1024' | '1536x1024' | '1024x1536'
    qualities: string[]      // 'low' | 'medium' | 'high'
    maxPromptLength: number  // 4000
    maxReferenceImages: number // 4
  }
  estimate: { max: Amount; min: Amount } | null  // null → price unavailable
  activeCount: number        // the user's unfinished generations
  activeLimit: number        // 3
  balance: Amount            // Phase 7
}

type Amount = { formatted: string; exact: string }  // '$0.0863', '0.086325000'
```

`estimate` is recomputed from the query string `size`, `quality`, `characters`, `references`; the page refreshes it with a debounced `router.reload({ only: ['estimate'], data })`. The stored estimate is always recomputed from the real prompt in `store`. The page counts `characters` as Unicode code points of the trimmed prompt (`[...prompt.trim()].length`, not `.length`, which counts UTF-16 units), so the preview agrees with the server's `mb_strlen` of the prompt after `TrimStrings`.

### Page `generations/Index` props

```ts
{
  generations: Paginated<{
    id: string               // uuid
    status: 'queued' | 'processing' | 'succeeded' | 'failed'
    statusDetail: string | null   // e.g. 'Waiting for a free slot — about 2 ahead of you'
    prompt: string
    size: string
    quality: string
    referenceImages: string[]
    estimatedCost: Amount
    actualCost: Amount | null     // null until final; '$0.0000' when failed
    imageUrl: string | null       // null unless succeeded and not expired
    imageExpired: boolean
    errorMessage: string | null   // null unless failed, even while a reason is kept for confirming
    createdAt: string
    completedAt: string | null
  }>
  hasActive: boolean         // drives polling
  balance: Amount            // Phase 7
}
```

No provider ids, rates, token counts, provider cost, or markup reach this page.

`statusDetail` is derived when the page is rendered, from columns that already exist — nothing extra is stored. For a `queued` generation, the first matching rule wins; for any other status it is `null`:

| Condition | `statusDetail` |
|-----------|----------------|
| has a `provider_id` | "Queued at Pixelforge" |
| `confirming_since` is set | "Confirming with Pixelforge…" |
| `submit_errors > 0` | "Pixelforge is busy — retrying" |
| 3 or more generations (all users) are accepted and unfinished | "Waiting for a free slot — about N ahead of you" (the line ends at "slot" when N is 0) |
| otherwise | "Sending to Pixelforge…" |

N is the number of `queued` generations without a `provider_id` and not confirming, across all users, with a smaller `id` (a confirming generation is never sent again, so it never takes a slot). It is an approximation and is worded as one: retry pauses differ per job, so the order in which waiting generations get a slot is not strictly first-in-first-out. The slot count and the waiting ids are each read once per page render, not once per card.

### Page `admin/report/Index` props

```ts
{
  filters: { startDate: string; endDate: string }   // UTC, inclusive
  days: Array<{
    date: string
    rows: Array<{ user: { id: number; name: string; email: string }
                  generations: number; spend: Amount; providerCost: Amount; profit: Amount }>
    total: { generations: number; spend: Amount; providerCost: Amount; profit: Amount }
  }>
  total: { generations: number; spend: Amount; providerCost: Amount; profit: Amount }
  reconciliation: Array<{ date: string; ours: Amount
                          pixelforge: Amount | null    // null → day not synced yet
                          oursGenerations: number; pixelforgeGenerations: number | null
                          oursTokens: number; pixelforgeTokens: number | null   // all four types summed
                          status: 'match' | 'mismatch' | 'awaiting_sync' | 'not_synced' }>
  usageSyncedAt: string | null                       // last successful sync
}
```

Every figure of ours — spend, provider cost, profit — is read from `generations` (`charge_nano`, `provider_cost_nano`, their difference) for succeeded rows grouped by the UTC date of `completed_at`. The ledger is not the source: a `charge` entry is dated when we learned of the success, which can fall on the next UTC day. The ledger is checked against `generations` by `app:audit-ledger` instead.

`reconciliation` is read from `provider_usage_days`; the page never calls Pixelforge. Amounts in this report are shown with all 9 decimals. Generation and token counts are shown next to the cost so a mismatch can be narrowed down; `status` is decided by cost alone, because the docs do not say whether failed generations are counted in `generations`.

Day `status`: `not_synced` when the day has no `provider_usage_days` row; `match` when the two amounts are equal; `awaiting_sync` when they differ and one of our generations for that day has `completed_at` later than the row's `synced_at` (our records are newer than the provider copy, which is refreshed every 10 minutes); `mismatch` otherwise.

### Shared props

```ts
{
  auth: {
    user: { id: number; name: string; email: string } | null   // Phase 1
    can: { viewAdminReport: boolean }                          // Phase 6
  }
}
```

`auth.user` is built field by field in `HandleInertiaRequests::share()`, replacing the starter kit's whole `User` model, so a new `users` column (such as `is_admin`) never reaches the browser by default. If the kit's own pages read another field, it is added to the list explicitly. `can.viewAdminReport` is computed from the `view-admin-report` Gate in `HandleInertiaRequests::share()`; `false` for guests. It only decides whether the sidebar shows the "Report" link — access is enforced by the route's `can:` middleware.

### Validation rules

| Request | Field | Rules |
|---------|-------|-------|
| `StoreGenerationRequest` | `prompt` | `required|string|max:4000` |
| | `size` | `required`, enum `GenerationSize` |
| | `quality` | `required`, enum `GenerationQuality` |
| | `reference_images` | `array|max:4` |
| | `reference_images.*` | `required|url:http,https|max:2048|distinct` |
| `EstimateGenerationRequest` (GET create) | `size`, `quality` | `sometimes`, enum |
| | `characters` | `sometimes|integer|min:0|max:4000` |
| | `references` | `sometimes|integer|min:0|max:4` |
| `ShowReportRequest` | `start_date`, `end_date` | `nullable|date_format:Y-m-d`; end ≥ start; span ≤ 92 days; default last 30 days |
| `StoreCreditPurchaseRequest` | `purchase_id` | `required|uuid`; the pack size comes from config, never from input |

`purchase_id` is generated by the page (`crypto.randomUUID()`) when it mounts and again after each successful purchase. `BuyCredits` inserts the entry with `insertOrIgnore` on `idempotency_key`; a repeat inserts nothing and gets the same redirect.

Checked inside `CreateGeneration` under a lock on the user row, reported as validation errors on `prompt`: pricing unavailable; the user already has 3 unfinished generations; (Phase 7) available balance below the estimate.

## Authorization

| Ability | Who is allowed | Enforced in |
|---------|----------------|-------------|
| `viewAny` Generation | any signed-in user; the query is scoped to `user_id = auth id` | `GenerationPolicy@viewAny` + controller query |
| `create` Generation | any signed-in user | `GenerationPolicy@create` via `StoreGenerationRequest::authorize()` |
| Deliver a webhook | holder of the signing secret | `VerifyPixelforgeSignature` route middleware |
| `view-admin-report` | `is_admin` users | Gate, `can:` route middleware |
| Buy credits | any signed-in user, for themselves only | `StoreCreditPurchaseRequest::authorize()`; the user id is never read from input |

There is no route that addresses a single generation, so there is no `view` / `update` / `delete` ability.

## UI/UX

**`generations/Create`** — prompt textarea with a character counter, size and quality selects, up to 4 reference-URL inputs (add / remove), price panel, submit button.
- Price panel: "Up to $0.0863" · "usually from $0.0582 · the exact amount is known once the image is ready". Dimmed while refreshing. "Price unavailable — try again shortly" with submit disabled when `estimate` is null.
- Submit disabled while `form.processing`, and when `activeCount >= activeLimit` with the hint "You have 3 generations in progress — wait for one to finish".
- Phase 7: balance with a "Buy credits" button; when the balance is below the estimate, submit is disabled with "Not enough credits — this needs up to $0.0863". The server check is the authority.
- Field errors next to each field.

**`generations/Index`** — cards, newest first, paginated.
- Status badge; under `queued`, the `statusDetail` line ("Sending to Pixelforge…", "Waiting for a free slot — about 2 ahead of you", "Pixelforge is busy — retrying", "Queued at Pixelforge", "Confirming with Pixelforge…").
- Costs: "Estimated up to $0.0863" and, once final, "Charged $0.0743" or "Not charged".
- Image when available; skeleton while in flight; "Image expired" placeholder after expiry; the failure message when failed.
- Empty state with a link to the generate page.
- Polls every 2 seconds with a partial reload of `generations` and `hasActive` (and `balance`) while `hasActive` is true, and stops otherwise.

**`admin/report/Index`** — date-range form, per-day tables with per-user rows and a total row, a grand total, and a reconciliation table with a badge per day — match, mismatch, "awaiting sync", or "not synced yet" — and a "Pixelforge data as of …" line. Non-admins get the standard 403 page. Admins see a "Report" link in the sidebar; other users do not.

User-facing failure messages (all end with "You were not charged."):

| Cause | Message |
|-------|---------|
| Provider `generation_failed` / `internal_error` | Pixelforge's `error.message` |
| `content_policy_violation` | "Pixelforge rejected this prompt." |
| `daily_limit_exceeded` | "Today's generation limit is used up. Try again tomorrow." |
| Deadline or transient retries exhausted | "Pixelforge is busy right now. Please try again." |
| `invalid_api_key`, `422`, `409 idempotency_key_reused`, anything unexpected | "Something went wrong on our side." (details logged) |

## Background Work

**`SubmitGeneration` job** (queued, one per generation, idempotent). It is dispatched after the creating transaction commits (`afterCommit`), so a worker can never pick it up before the generation row exists — true today only because the queue shares the database. Timeouts are set explicitly and nest: the HTTP client's connect timeout is 5 s and its total timeout 15 s, the job's `$timeout` is 30 s, and the queue's `retry_after` stays at 90 s. A hung call to Pixelforge therefore ends as a timeout inside the job (leaving `create_outcome_unknown` set) instead of the queue starting a second copy of the job beside it. The values live in `config/pixelforge.php`.
1. Load the generation; stop if it is final, already has a `provider_id`, or has `confirming_since` set.
2. If older than the 3-minute deadline, or the next pause would end after it → give up (busy). The job never sleeps past the deadline to honor a long `Retry-After`.
3. If 3 or more of our generations are accepted and unfinished → release for 5 seconds without calling Pixelforge.
4. **Write-ahead**: under the row lock, repeat the checks of step 1 on the freshly read row (stop if they no longer pass), remember the current `create_outcome_unknown`, then set it to `true` together with `last_submit_at = now` in a write that is committed before the HTTP call. If the worker dies mid-call (deploy, out of memory, the job's `$timeout`), the flag is already on disk and reconcile pass 2 will look for the generation.
5. `POST /v1/generations` with `Idempotency-Key: <uuid>` and `metadata.generation_id`. The body is built only from the stored row, with a fixed key order, so a retry — even after a deploy — is byte-for-byte the first request.
   - `202` → `ApplyGenerationUpdate` with the returned object.
   - `429 concurrency_limit_exceeded` → release with a growing pause; does not count as an error.
   - `429 rate_limit_exceeded`, `503 overloaded`, other 5xx, timeout, connection error → increment `submit_errors`. One initial call plus at most 3 retries: on the 4th transient error → give up (busy); otherwise release with growing backoff, never below `Retry-After`.
   - Timeout, connection error, or an unexpected 5xx leaves `create_outcome_unknown` set, because Pixelforge may have created the generation. A definite rejection (`429`, `503 overloaded`, `400`, `401`, `422`) says only that **this** call created nothing, so it puts the flag back to the value remembered in step 4 — it never clears a flag left by an earlier call that ended without an answer. The flag is put back under the row lock and only if the row still has no `provider_id`; if a provider object was applied in the meantime, the job changes nothing and stops.
   - `409 idempotency_key_reused` → proof that a generation already exists under our key with a different body. The flag stays set, a critical error is logged, and the job gives up ("something went wrong") — which, with the flag set, means confirming; pass 2 then finds the provider's generation.
   - Anything else → give up with the matching message.
6. Attempts are unlimited, bounded by `retryUntil` (deadline plus a margin); the `failed()` hook gives up (busy) as a backstop.

"Give up" is defined in Generation Lifecycle: a plain failure when every create call got a definite answer, confirming otherwise.

**`pixelforge:reconcile` command** (scheduled every minute, without overlapping) — three passes:
1. **Accepted, not final**: for up to 20 generations that have a `provider_id`, are not final, and were not updated for 2 minutes, `GET /v1/generations/{id}` → `ApplyGenerationUpdate`; the row is touched so it is polled at most every 2 minutes. `404` → `FailGeneration`. A `429` ends the pass for this run, so polling does not eat the per-minute budget (60 requests, shared by the whole account) that create calls need. There is no time limit: an accepted generation is polled until Pixelforge reports a final state, because Pixelforge may still bill it.
2. **Create outcome unknown**: for generations with `create_outcome_unknown` and no `provider_id` — whatever their local status, including app-failed — page through `GET /v1/generations` (newest first, 100 per page) back to the oldest such generation's `created_at`, match on `metadata.generation_id`, and hand each match to `ApplyGenerationUpdate`. A generation is settled as never created — its flag cleared — only by a scan that started at least 60 seconds after its `last_submit_at`, read every page back to its `created_at` without an error, and did not find it. A generation settled this way that has `confirming_since` set is then failed with `FailGeneration` and its stored reason — the one moment a confirming generation becomes `failed`. A scan that fails part-way (429, 503, timeout) clears nothing; the next run starts over. Confirming has no time limit, so it cannot end in a wrong answer; it also cannot go unnoticed: each run logs a critical error for every generation that has been confirming for more than 15 minutes. The flag is never cleared by elapsed time alone, because the list endpoint is most likely to fail exactly when create calls time out.
3. **Never submitted**: generations that are `queued`, have no `provider_id`, are not confirming, and are older than the job's `retryUntil` plus one minute → give up (busy): failed when no create call is unaccounted for, confirming otherwise. This catches a generation whose job was lost, which would otherwise stay `queued` forever and occupy one of its owner's 3 places (and, from Phase 7, a hold). `create_outcome_unknown` is left as it is, so pass 2 still looks for the generation — including one whose worker died during the create call, because the flag was written before the call.

**`pixelforge:refresh-pricing` command** (every 5 minutes, and once on deploy): stores `GET /v1/pricing` in the cache.

**`pixelforge:sync-usage` command** (Phase 6; every 10 minutes): one `GET /v1/usage` call for the last 92 days, upserted into `provider_usage_days`.

**`app:make-admin {email}` command** (Phase 6): sets `is_admin`.

**`app:audit-ledger` command** (Phase 3; run by hand, in tests, and in the deploy checklist): read-only; exits non-zero and lists the offending rows unless all of these hold:
1. the sum of `charge` entries equals minus the sum of `generations.charge_nano`, per user and overall;
2. every `succeeded` generation has exactly one `charge` entry of minus its `charge_nano`, and no other generation has one;
3. (Phase 7) every final generation with a `hold` has a `release` of the opposite amount.

## Migration & Compatibility

- All tables are new; nothing is backfilled in Phases 1–6.
- **Phase 7**: users who generated before balances existed have a negative ledger sum. One migration inserts an `adjustment` entry that brings each negative balance to zero. Each entry carries a `note` ("opening balance before credits"). It is additive and its rollback does nothing: ledger rows are never deleted, and a leftover adjustment is harmless without the balance feature.
- Removing account deletion drops the starter kit's route, controller action, settings UI, and its test.

## Risks & Impact Review

#### A create call times out but Pixelforge created the generation
- **Scenario**: every submit attempt times out, the job gives up, and Pixelforge later completes and bills the generation.
- **Severity**: High
- **Affected area**: cost records, admin reconciliation, balances
- **Mitigation**: retries reuse the idempotency key. The generation is not failed while the outcome is unknown: it stays `queued` with its hold ("Confirming with Pixelforge…") and the reconcile command looks for it in Pixelforge's generation list by our UUID, so this does not depend on webhooks. It is failed, and the hold released, only after a complete scan proves it was never created.
- **Residual risk**: while Pixelforge's list endpoint keeps failing, the generation stays in confirming — one of its owner's 3 places and its hold stay taken, nothing is charged. It ends by itself once a scan completes; a critical log after 15 minutes makes a long wait visible. Accepted: reserved-but-not-charged is the honest state, and nothing can be generated while Pixelforge is down anyway. The app-failure override remains for paths outside this one (a `404` on an accepted generation); there `failed` can still turn into `succeeded` after the hold was released.

#### Rates change between the estimate and creation
- **Scenario**: Pixelforge changes prices while our cached copy is still the old one — normally up to 5 minutes, up to 10 when refreshes are failing; the generation is billed at new, higher rates.
- **Severity**: Low
- **Affected area**: estimate vs actual
- **Mitigation**: the actual cost always uses the generation's own `rates`; a difference between them and the cached rates is logged at acceptance.
- **Residual risk**: the charge can exceed the shown estimate — and, with balances, the hold — once. Accepted: exact cost + 25% is the brief's rule.

#### Pixelforge publishes a rate we cannot bill exactly
- **Scenario**: a rate gets more than 3 decimals (not a whole number of nanodollars per token) and a generation is accepted at it before our next pricing refresh notices.
- **Severity**: Low
- **Affected area**: cost of that generation
- **Mitigation**: the pricing refresh rejects such a response, so submissions stop within 10 minutes at most; the window is the time between Pixelforge's change and our next refresh (up to 5 minutes).
- **Residual risk**: a generation accepted inside that window cannot be costed when it succeeds. `ApplyGenerationUpdate` throws and logs a critical error rather than record a rounded amount; the generation stays unfinished and visible (the webhook is retried, reconcile keeps polling) until the money unit is widened by hand. Accepted: stuck and loud is better than billed wrong.

#### Row locks do nothing on SQLite
- **Scenario**: tests pass on SQLite while a race exists on Postgres, or the reverse.
- **Severity**: Medium
- **Affected area**: charges, holds, per-user cap
- **Mitigation**: correctness of "charged once" rests on unique indexes, which behave the same on both; locks only prevent wasted work and over-admission.
- **Residual risk**: true concurrency is not exercised by the test suite.

#### Limits are shared across the whole Pixelforge account
- **Scenario**: local development uses the same account's slots and per-minute budget as production.
- **Severity**: Low
- **Affected area**: submission latency
- **Mitigation**: provider `concurrency_limit_exceeded` is handled even when our own count shows a free slot.
- **Residual risk**: slower submissions while developing against the same account.

#### Wrong key or secret in an environment
- **Scenario**: the deployed app uses the local key's signing secret; every webhook is rejected.
- **Severity**: Medium
- **Affected area**: live status
- **Mitigation**: reconciliation still completes generations within a few minutes; the deploy checklist includes "Send test event" from the Pixelforge dashboard.
- **Residual risk**: none after the checklist passes.

## Phasing

### Phase 1: Scaffold and foundations
1. Generate the starter kit in a temporary directory and move it into the repository, keeping `AGENTS.md`, `CLAUDE.md`, `.ai/`, `.claude/`, `.codex/`, `.mcp.json*`; merge `.gitignore` and `README.md`. Resolve every `TODO(scaffold)` note. Validation commands pass on the untouched kit.
2. Remove account deletion; drop email verification from the route middleware; point `/` and the dashboard at `generations.create` (placeholder page); replace the whole-model `auth.user` shared prop with the explicit array and align the kit's TypeScript `User` type.
3. Config (`services.pixelforge`, `pixelforge.php`) and `.env.example` entries.
4. `Money` and `PricingCalculator` with unit tests, including the docs' worked example.
5. `PixelforgeClient` (create, retrieve, list, pricing, usage) with typed results, typed errors, and explicit connect / total timeouts from config; tested with `Http::fake()`.
6. `pixelforge:refresh-pricing` and its schedule.

### Phase 2: Generate (AC-1, AC-2, AC-11, AC-12)
1. Migrations, models, enums, factories for `generations` and `credit_entries`; `GenerationPolicy`.
2. `generations/Create` with the server-computed estimate.
3. `StoreGenerationRequest` + `CreateGeneration` (per-user cap, pricing-unavailable check) and a minimal `generations/Index` so the redirect lands.
4. `SubmitGeneration`, `ApplyGenerationUpdate` (accept path), `FailGeneration`, with the slot gate, backoff, deadline, and error counter.

### Phase 3: Webhooks and exact cost (AC-3, AC-4, AC-5, AC-6, AC-7, AC-8, AC-18)
1. `webhook_events` migration and model.
2. `VerifyPixelforgeSignature` middleware, the invokable controller, and the `HandlePixelforgeEvent` Action (dedupe with `insertOrIgnore`, routing to `ApplyGenerationUpdate`).
3. Full transition table in `ApplyGenerationUpdate`, cost computation, `charge` entry.
4. `pixelforge:reconcile` and its schedule.
5. `app:audit-ledger` (invariants 1–2).

### Phase 4: History (AC-9, AC-10)
1. `GenerationResource` and the full `generations/Index` page with every state.
2. Status detail and queue position; polling while active.

### Phase 5: Deploy
1. Laravel Cloud environment: Postgres, worker, scheduler, hibernation off, production Pixelforge key and secret.
2. Set the webhook URL on the production key; "Send test event"; run `[succeed]`, `[fail]`, `[duplicate]`, `[slow]`, `[overloaded]`, `[blocked]` prompts and compare totals with the Pixelforge dashboard.

### Phase 6: Admin report (AC-13, AC-14)
1. `is_admin` migration, gate, `app:make-admin`.
2. `provider_usage_days` migration and `pixelforge:sync-usage`.
3. Report query and page with the reconciliation table.
4. Shared prop `auth.can.viewAdminReport` and the sidebar link.

### Phase 7: Balances (AC-15, AC-16, AC-17)
1. Adjustment migration; balance query; `BuyCredits` action, route, and button.
2. Hold on create, release on every final transition, affordability check; balance on both generation pages; `app:audit-ledger` invariant 3.

## Testing Strategy

- Unit: `MoneyTest` — parsing and formatting without floats, rejects rates with more than 3 decimals, rounds charges up and balances down.
- Unit: `PricingCalculatorTest` — the docs' worked example equals `0.373875000`; worst-case and minimum token counts, including a base of 20 tokens giving exactly 23 (no float drift); markup rounding.
- Feature: `SharedPropsTest` — `auth.user` holds exactly `id`, `name`, `email` for a signed-in user and is `null` for a guest.
- Feature: `PixelforgeClientTest` — request shape (idempotency key, metadata), mapping of every documented error code, `Retry-After` parsing.
- Feature: `Generation/CreateGenerationPageTest` — estimate for given query values (AC-1); price unavailable when the cached pricing is missing or stale; no HTTP call is made by the page; guest redirected.
- Feature: `Pixelforge/RefreshPricingTest`, `Pixelforge/SyncUsageTest` — the commands store the provider's response; a provider error leaves the previous copy intact; a pricing response with a 4-decimal rate is not stored.
- Feature: `Generation/StoreGenerationTest` — happy path stores the estimate and queues the job (AC-2); each validation rule; 4th unfinished generation rejected (AC-12); guest redirected.
- Feature: `Generation/SubmitGenerationTest` — accepted; slot gate releases without an HTTP call; `429` / `503` are retried and the generation fails with the busy message, cost `0`, on the 4th transient error (exactly 4 calls) or at the deadline (AC-11); a `Retry-After` reaching past the deadline fails at once; `concurrency_limit_exceeded` does not count as an error; `create_outcome_unknown` is already `true` in the database while the HTTP call is in flight; a timeout leaves it set, a `503` on a first call puts it back to `false`, and a `503` after an earlier timeout leaves it set; `409 idempotency_key_reused` keeps the flag and leaves the generation confirming; giving up after a timeout (deadline, 4th error, or a permanent error on a later call) leaves the generation `queued` with `confirming_since` and the stored reason instead of failing it, and a job run for a confirming generation makes no HTTP call; a permanent error fails at once only when no earlier call is unanswered; a `processing` webhook applied between a rejection and the job's give-up leaves the generation `processing` with its `provider_id`, flag clear, and hold, so pass 1 can settle it; a retried job reuses the same idempotency key; the job is dispatched only after the creating transaction commits.
- Feature: `Webhook/PixelforgeWebhookTest` — success records exact cost and one charge (AC-3); failure records `$0` and no charge (AC-4); the same event twice changes nothing and both deliveries get `204` (AC-5); `processing` after `succeeded` changes nothing (AC-6); bad, missing, stale, and future-dated signatures get `400` and store nothing (AC-7); event before the create response is matched by `metadata.generation_id`; `ping` and unknown generation get `204`.
- Feature: `Generation/ApplyGenerationUpdateTest` — every row of the transition table, including an app failure overridden by a provider result. From Phase 7: app failure → success, app failure → processing → success, and app failure → provider failure each end with exactly one `release` — equal to minus the hold — and at most one `charge`. A succeeded object with a missing token field or a wrong `total_tokens` throws and changes nothing.
- Feature: `CreditEntryTest` — updating or deleting an entry throws; an entry with the wrong sign for its type is refused.
- Feature: `Credit/AuditLedgerTest` — the command passes on a consistent ledger and fails, naming the row, for a succeeded generation without a charge, a charge of the wrong amount, and (Phase 7) a final generation with an unreleased hold.
- Feature: `Generation/ReconcileGenerationsTest` — a stale generation is completed from `GET /v1/generations/{id}` (AC-8); fresh ones are skipped; `404` fails it; a generation with a lost create response and no webhooks is found in the provider list by UUID and completed, including after an app timeout; an unmatched one has its flag cleared by a complete scan started 60 seconds after its last submit, and keeps the flag when the scan is too early or fails part-way; a `queued` generation with no `provider_id` past `retryUntil` is failed with the busy message when its flag is off and becomes confirming when it is on; a confirming generation is completed when the scan finds it, is failed with its stored reason when a complete scan does not, and stays confirming — with a critical log after 15 minutes — while scans fail (AC-18); a `429` during pass 1 ends the pass.
- Feature: `Generation/GenerationIndexTest` — own generations only, newest first, prop shape, `hasActive`, each `statusDetail` rule for a queued generation, and `errorMessage` for a failed one (AC-9); expired image yields `imageUrl: null`, `imageExpired: true` (AC-10); no provider fields in props; guest redirected.
- Feature: `Admin/ReportTest` — per-day, per-user figures and totals by UTC completion day (AC-13); reconciliation rows with a match, a mismatch, an awaiting-sync day (a generation completed after `synced_at`), and a not-yet-synced day from `provider_usage_days` (AC-14); a generation completed at 23:59 UTC whose charge entry was written after midnight is reported on the day it completed; invalid date range; non-admin gets 403; guest redirected; `auth.can.viewAdminReport` is `true` for an admin and `false` for another user.
- Feature: `Credit/BuyCreditsTest` — balance grows by `$5.00`, and a second request with the same `purchase_id` adds nothing (AC-15); missing or malformed `purchase_id` is a validation error; guest redirected.
- Feature: `Credit/BalanceEnforcementTest` — submission rejected below the estimate (AC-16); hold on create, release + charge on success, release only on failure, and the ledger sum after each (AC-17); a confirming generation keeps its hold and still counts against the available balance.

## Changelog

### 2026-12-01
- Initial specification. Open Questions Q1–Q5 answered by the user and recorded in Design Decisions.

### Review — 2026-12-01
- Admin report gets a sidebar link for admins, driven by a new shared prop `auth.can.viewAdminReport` (approved by the user; replaces the assumption that shared props are not changed).
- Shared prop `auth.user` becomes an explicit `id` / `name` / `email` array instead of the starter kit's whole model (approved by the user); `SharedPropsTest` added.
- Reconcile pass 2: `create_outcome_unknown` is cleared only by a complete, error-free scan started 60 seconds after the last submit — no longer by a 10-minute timer, which could drop a billed generation while Pixelforge's list endpoint was failing.
- Reconcile pass 3 added: a `queued` generation with no `provider_id` past `retryUntil` is failed, so a lost job cannot leave it stuck.
- Admin reconciliation: `matches` replaced by a four-value `status`; a day whose generations completed after the last usage sync shows "awaiting sync" instead of a mismatch (AC-14 reworded).
- Webhook split into `VerifyPixelforgeSignature` middleware, a thin controller, and the `HandlePixelforgeEvent` Action; duplicates are detected with `insertOrIgnore`.
- AC-4 and AC-11 no longer contain history-page behavior that is only built in Phase 4; it moved to AC-9. `statusDetail` derivation rules defined; queue position is worded as approximate.
- Pricing refresh rejects a response with a rate that cannot be billed exactly; the remaining window is recorded in Risks.
- Worst-case and minimum text tokens are computed in integer basis points, not floats.
- `SubmitGeneration` is dispatched `afterCommit`; HTTP, job, and queue timeouts are set explicitly and nest (5 s / 15 s → 30 s → 90 s).

### Review (financial) — 2026-12-01
- `create_outcome_unknown` is written before the create call (write-ahead) and a definite rejection only restores its earlier value, so a worker killed mid-call or a `503` after a timeout can no longer hide a generation Pixelforge created.
- `409 idempotency_key_reused` is treated as proof that a provider generation exists: flag kept, critical log. The create body is built deterministically from the stored row.
- Credit purchases are idempotent (`purchase_id` → unique `credit_entries.idempotency_key`); AC-15 extended.
- Ledger rules are enforced: CHECK constraints on Postgres, model guards against update / delete / wrong sign, `note` on adjustments; the Phase 7 rollback no longer deletes ledger rows.
- A release is exactly minus its hold; `app:audit-ledger` checks ledger-vs-generations invariants.
- The admin report reads all of our figures from `generations` by `completed_at`; reconciliation also shows generation and token counts.
- Stale-pricing limit lowered from 30 to 10 minutes; Risks corrected; rate drift is logged at acceptance.
- Incomplete or inconsistent `usage` on a succeeded object throws instead of being billed as zero; a second, different `succeeded` object is logged as critical.
- Wording: per-user cap ("already has 3"), signature check (`hash_equals`, past and future timestamps), code-point character count in the preview, a `429` ends reconcile pass 1.
- Q1 answered by the user: a generation is never failed while its create outcome is unknown. New `confirming_since` column and "Confirming with Pixelforge…" status line; the job and reconcile pass 3 "give up" instead of failing; pass 2 fails a confirming generation only after a complete scan and logs a critical error after 15 minutes; AC-11 narrowed, AC-18 added; first risk rewritten.

### Cross-validation — Codex — 2026-12-01
- **Verdict**: Needs changes → all findings fixed in this revision
- **Accepted**: 4
  - Generation Lifecycle → releasing a hold is one conditional step (only if a hold exists and no release yet), so a late provider result after an app failure cannot hit the unique index; tests added.
  - Background Work → `create_outcome_unknown` flag and a second reconcile pass that finds generations in Pixelforge's list by UUID; the one-hour app timeout for accepted generations is removed (they are polled until final).
  - Background Work / Testing → retry budget stated once: one initial call plus 3 retries, fail on the 4th transient error; a `Retry-After` past the deadline fails at once.
  - Money Model / admin report → no provider calls from web requests: pricing and usage are synced by scheduled commands (`provider_usage_days` table added).
- **Rejected**: 0
- **New open questions**: none

### Cross-validation — Codex — 2026-12-01 (second run, after the financial review)
- **Verdict**: Needs changes → both findings fixed in this revision
- **Accepted**: 2
  - Generation Lifecycle / Background Work → `giveUp`, the write-ahead step, and the flag restore act on the row re-read under its lock and do nothing once a `provider_id` or a final state exists, so a webhook arriving during rejection handling can no longer get an accepted generation failed and its hold released; interleaving test added.
  - Proposed Solution / Design Decisions / Testing → remaining "fail at once" wording routed through "give up" (confirm first when a create call is unanswered).
- **Rejected**: 0
- **New open questions**: none

### Phase 1 implemented — 2026-12-01
- Starter kit generated from its current branch (Laravel 13, Inertia 3, Tailwind 4, shadcn-vue on reka-ui, Wayfinder); the Packagist release was an outdated Laravel 12 kit without Pest or Wayfinder. Pest 5 added the way `laravel new --pest` does (dependency approved by the user 2026-12-01); the kit's own tests stay PHPUnit classes, which Pest runs. The kit lints with Vite+ (`vp check`: oxlint + formatting) instead of ESLint and ships PHPStan (Larastan, level 7); `AGENTS.md`, the guides, `review-gate`, and `check-and-commit` now name the real commands and every `TODO(scaffold)` is resolved. The kit's `.github` CI workflow was not copied (Ask First: CI).
- Account deletion removed (route, controller action, request, settings component, tests; a test asserts the route is gone). The `verified` middleware is dropped; Fortify's email-verification feature itself stays, so the optional "verify your email" link still works. `/` and `/dashboard` redirect to `generations.create`, a placeholder page until Phase 2; the main navigation item "Dashboard" became "Generate" (accepted by the user 2026-12-01). `auth.user` is `{ id, name, email }` or `null`; the TypeScript `User` type and the avatar markup follow it.
- `config/pixelforge.php` (markup, timeouts, submit and reconcile limits, pricing cache) and `services.pixelforge` (base URL, key, webhook secret); `.env.example` gains the three `PIXELFORGE_*` entries.
- `Money`, `PricingCalculator`, and the Pixelforge DTOs (`Pricing`, `Rates`, `TokenUsage`, `ProviderGeneration`, `NewGeneration`, `GenerationPage`, `UsageDay`). `GenerationStatus`, `GenerationSize`, `GenerationQuality` enums added now because the calculator and client use them (Phase 2 listed them).
- `PixelforgeClient` (create, retrieve, list, pricing, usage) with `PixelforgeUnreachable`, `PixelforgeRequestFailed` (`PixelforgeErrorCode`, `isDefiniteRejection()`, `Retry-After`), and `InvalidProviderData`.
- `pixelforge:refresh-pricing` every 5 minutes without overlapping, writing `PricingCache`; a copy older than 10 minutes reads as missing.
- Tests: `MoneyTest`, `PricingCalculatorTest`, `Pixelforge/ProviderDataTest`, `SharedPropsTest`, `Pixelforge/PixelforgeClientTest`, `Pixelforge/RefreshPricingTest`, plus the kit tests adjusted for the removed features (166 passing).

### Phase 1 code review — 2026-12-01
Two independent reviews (Laravel practice; elegance, duplication, dead code). Applied with the user's approval:
- `PixelforgeRequestFailed::isDefiniteRejection()` is `false` for `409 idempotency_key_reused`: it proves a generation exists under our key, so the write-ahead flag must stay set (Background Work, step 5).
- `pixelforge:refresh-pricing` overlap lock expires after 2 minutes instead of the default 24 hours.
- `PixelforgeClient::fromConfig()` throws when the base URL or API key is empty instead of turning every call into a 401 rejection.
- Provider timestamps must be ISO 8601 with a zone; metadata keeps string values only; a pricing copy dated in the future is treated as missing (`fetched_at` stored as a Unix timestamp).
- Shared `auth.user` type is `User | null`, matching the contract; the authenticated components narrow it.
- Shared `ProviderFields` readers replace three copies of the same checks; `TokenUsage::FIELDS` / `fromCounts()`; best and worst case share one calculation; the client's `json()` / `mapData()` replace repeated send-decode-map code.
- Dead code removed: `PlaceholderPattern.vue`, `NavFooter.vue`, the kit's `ExampleTest`, the `Welcome` layout case in `app.ts` (approved). The starter kit's "Repository" / "Documentation" links are removed and the logo links to the generate page (approved). Fortify `home` is `/generations/create`, so sign-in no longer passes through the `/dashboard` redirect (approved).
- Rejected: argument checks on `listGenerations()` / `usage()` (only our code calls them; Pixelforge answers 422), trimming `Money` methods that later phases use, merging the kit's header and sidebar navigation.
- 173 tests passing.

### Phase 2 implemented — 2026-12-01
- `generations` and `credit_entries` migrations with the planned columns, indexes, and (Postgres only) sign / non-negative CHECK constraints; `Generation` and `CreditEntry` models with enum casts; `CreditEntry` refuses a wrong sign, an adjustment without a note, and any update or delete. `FailureSource`, `CreditEntryType`, and `FailureReason` (the four user-facing "You were not charged." messages) enums; factories with `accepted`, `processing`, `confirming`, `failedByApp` states; `GenerationPolicy` (`viewAny`, `create`).
- `GET /generations/create` computes the estimate on the server from the query string (`size`, `quality`, `characters`, `references`, validated by `EstimateGenerationRequest`) and the cached pricing only; the page refreshes it with a debounced partial reload, dims it while loading, and disables submit when prices are unavailable or the user has 3 unfinished generations. The preview caps `characters` at 4,000 so an over-long prompt still shows a price; submitting reports the length error.
- `POST /generations` (`StoreGenerationRequest` with typed accessors) → `CreateGeneration`: user row locked, pricing-unavailable and per-user-cap checks as validation errors on `prompt`, queued row with the worst-case estimate and `markup_bps`, `SubmitGeneration` dispatched `afterCommit`; redirect to `generations.index` with a toast. `generations/Index` is the minimal paginated history (own generations, newest first; failure message only on `failed`).
- `SubmitGeneration`: deadline, slot gate, write-ahead flag, definite-rejection restore under lock (skipped once a `provider_id` is known), transient pauses `[2, 5, 10]` s never below `Retry-After` (new config `submit.transient_backoff_seconds`), `concurrency_limit_exceeded` pause 5·2ⁿ capped at 60 s by attempt number, `409` → critical log and confirming, permanent errors → `GiveUpGeneration`, `failed()` backstop gives up as busy. An unexplained 5xx and an unreadable 2xx count as transient errors with the flag left set. `GiveUpGeneration`, `FailGeneration`, and `ApplyGenerationUpdate` (accept path: uuid / provider-id check, rates stored with a drift warning, `queued` → `processing`, confirming cleared).
- Added beyond the plan (to confirm): a "History" item in the main navigation next to "Generate".
- Local environment (approved by the user 2026-12-01): Laravel Sail with Postgres (`compose.yaml`; `laravel/sail` was already a dev dependency, bumped to `^1.71`). `composer test:pgsql` runs the suite on Postgres inside Sail; `DatabaseConstraintsTest` covers the Postgres-only CHECK constraints and skips on SQLite. Smoke-tested against the real Pixelforge API: `[succeed]` accepted (provider id stored, flag cleared), `[blocked]` failed at once, `[overloaded]` failed as busy after 4 calls, the 4th unfinished generation rejected by the server.
- Tests: `Generation/CreateGenerationPageTest`, `Generation/StoreGenerationTest`, `Generation/SubmitGenerationTest`, `CreditEntryTest`; the fake Pixelforge config and `Http::preventStrayRequests()` now also apply to `Feature/Generation` (259 passing).

### Phase 3 implemented — 2026-12-01
- Webhook format confirmed from the API reference: event `{ id: evt_…, object: "event", type, created_at, data: { object: <generation> } }`; types `generation.processing`, `generation.succeeded`, `generation.failed`, `ping`; header `Pixelforge-Signature: t=…,v1=…`. The docs state no tolerance window (their Laravel example uses 300 s, now `pixelforge.webhook.tolerance_seconds`) and do not mention several `v1` values; any matching `v1` is accepted. Each API key has its own webhook URL and secret, set in the dashboard; local URLs are refused.
- `webhook_events` table and `WebhookEvent` model. `POST /webhooks/pixelforge` is registered from `routes/webhooks.php` outside the `web` group (`bootstrap/app.php` `then:`), behind `VerifyPixelforgeSignature` (raw body, `hash_equals`, ±300 s, `400` on any failure and when no secret is configured — the latter logged as critical). `HandlePixelforgeEvent` stores the event with `insertOrIgnore` and applies only a new insert, finding the generation by `metadata.generation_id`, then by provider id. A generation object that cannot be read or billed answers `500`, so the insert rolls back and Pixelforge retries.
- `ApplyGenerationUpdate` implements the full transition table: exact cost from the object's own `usage` and `rates`, `charge_nano = ceil(cost × 1.25)`, one `charge` ledger entry; provider failures cost `0` with Pixelforge's message (fallback "Pixelforge could not generate this image. You were not charged."); an app failure is cleared and overridden by a later provider object; a second success with different usage is logged as critical. Billing happens before any write, so an unbillable success changes nothing.
- `pixelforge:reconcile` (`ReconcileGenerations` action, every minute, overlap lock 10 minutes): pass 1 polls up to 20 quiet accepted generations (`404` → app failure `provider_not_found`; `429` ends the pass; every polled row is touched); pass 2 pages through the list newest first, stopping 5 minutes before the oldest candidate's `created_at` (clock-skew margin — the list has no date filter), applies matches, and clears the flag only after a complete scan started ≥ 60 s after the last create call, failing a confirming generation with its stored reason; confirming > 15 minutes is logged as critical every run; pass 3 gives up (busy) on unaccepted, non-confirming generations older than `retryUntil` + 1 minute.
- `app:audit-ledger` checks invariants 1–2 read-only and lists each offending row.
- Smoke-tested against the real API: without webhooks, `pixelforge:reconcile` completed `[succeed]` / `[slow]` (charges exact to the nanodollar, below the estimate) and `[fail]` (cost 0, Pixelforge's message). With real webhooks through a temporary Cloudflare quick tunnel: the dashboard's test event (`ping`) passed signature verification; `[succeed]` and `[fail]` were settled by webhooks within ~30 s; `[duplicate]`'s repeated deliveries were ignored (two inserts skipped, nothing changed); `app:audit-ledger` consistent.
- Tests: `Generation/ApplyGenerationUpdateTest`, `Webhook/PixelforgeWebhookTest`, `Generation/ReconcileGenerationsTest`, `Credit/AuditLedgerTest`; a shared `providerObject()` helper in `tests/Pest.php` (350 passing on SQLite and on Postgres).
- Review fixes (two review passes, Laravel and simplification):
  - `generations.error_message` is `text` (the migration was edited in place: it exists only on this branch). Pixelforge messages have no documented length, and a varchar overflow on Postgres would have failed the webhook and stuck reconcile on that row. `error_code` is cut at 250 characters.
  - The webhook looks a generation up by our uuid only, and only when the value is a uuid: a non-uuid `metadata.generation_id` gets 204 instead of a Postgres error and 500.
  - `listGenerations` sets aside items it cannot read (`GenerationPage::$unreadable`, with our uuid when present). The scan skips other generations' unreadable items and is incomplete only if one of ours is unreadable.
  - Reconcile is bounded and per-row safe: pass 1 stops on an unreachable Pixelforge as well as on 429; the scan stops at `reconcile.max_scan_pages` (20) and counts as incomplete; an unexpected exception on one row is reported and the run continues; pass 3 uses `eachById`.
  - Simplifications: a `Bill` value object; reconcile passes are private; `SubmitGeneration::retryWindowSeconds()` is the single source for the job window; slack values moved to config (`clock_skew_seconds`, `lost_job_grace_seconds`); a `GenerationFactory::succeeded()` state; shared `EXAMPLE_PROVIDER_COST` / `EXAMPLE_CHARGE` test constants and `FailureReason::Busy->message()` instead of copied strings.
  - New tests cover these, including Postgres-only behavior (non-uuid metadata, long message), and run green on SQLite and Postgres (365 each).
- Tests run on Postgres only (decided by the user 2026-12-01): `phpunit.xml` points at the Sail `pgsql` service and the `testing` database, the suite runs with `vendor/bin/sail artisan test` (`composer test` calls it), and SQLite is no longer supported. `composer test:pgsql` is gone; the CHECK constraints in the migrations and `DatabaseConstraintsTest` are no longer conditional on the driver. AGENTS.md, the testing/backend/smoke guides, `review-gate`, `check-and-commit`, and the README were updated. `.env.example` now holds the Sail Postgres settings (approved), and PHPStan runs with `--memory-limit=512M` (approved): a run with a cold cache crashed at PHP's default 128M.

### Phase 4 implemented — 2026-12-01
- `GenerationResource` shapes each history card exactly as the `generations/Index` contract: `statusDetail`, `referenceImages`, `actualCost` (null until final, `$0.0000` when failed), `imageUrl` (null unless succeeded and not expired), `imageExpired`, `errorMessage` (only when failed — a confirming generation's kept reason stays hidden), `completedAt`. No provider ids, rates, tokens, provider cost, or markup.
- `statusDetail` follows the five rules in order. `App\Support\GenerationQueue` reads the slot count and the ids of waiting generations at most once per render, and only when a card needs them; `Generation::providerSlotsAreFull()` is now shared with `SubmitGeneration`'s slot gate.
- `hasActive` covers all of the user's generations, not only the current page; the list paginates with `withQueryString()`.
- The page renders each card with a new `GenerationCard` component: image (opens the full image in a new tab), skeleton while in flight, "Image expired" / "No image" placeholder (the latter, for failed generations, is beyond the UI/UX section; accepted by the user 2026-12-01), status badge with the detail line, "Estimated up to", then "Charged" or "Not charged". It polls `generations` and `hasActive` every 2 seconds with `usePoll` while `hasActive` is true and stops otherwise.
- Smoke-tested in Sail against the real API: a `[slow]` generation moved from "Sending to Pixelforge…" to "Queued at Pixelforge" without a reload, then to `succeeded` with its image and "Charged $0.0693" once `pixelforge:reconcile` polled it; polling stopped afterwards (no requests in 7 s); an image URL set to expired by hand shows the "Image expired" placeholder; `app:audit-ledger` consistent.
- Queue position excludes confirming generations (decided by the user 2026-12-01): the job never sends them again and reconcile pass 2 settles them, so counting them overstated N. The `statusDetail` section now says so.
- Review fixes (two review passes, Laravel and simplification; applied with the user's approval):
  - A failed image load switches the card to the "Image expired" placeholder, so a URL that expires while the page is open (polling has stopped by then) or arrives without an expiry never shows as a broken image. The card also shows when the generation finished.
  - Polling uses `mode: 'rest'`: the next reload starts 2 seconds after the previous answer, so slow reloads never stack.
  - `imageUrl` is sent only when it is `https://`; a provider value can never become a `javascript:` link.
  - `actualCost` is `$0` only for a failed generation; a succeeded one shows its charge (`Generation::charge()`), and a missing charge stays `null` instead of a made-up `$0`.
  - `Generation::waitingToSubmit()` scope (queued, no provider id, not confirming) is shared by the queue position and reconcile pass 3; the waiting ids are plucked without building models.
  - The Phase 2 history tests left in `StoreGenerationTest` were removed (covered by `GenerationIndexTest`); the query-count test compares 1 card with 5 instead of matching SQL text; expiry tests freeze time and cover the boundary.
  - Tests: `Generation/GenerationIndexTest` (26 cases).

### Phase 5 deployed — 2026-12-01
- Laravel Cloud, environment `production` (US East), deployed from `main` (`https://pixelforge-production-fmuiu5.laravel.cloud`): Serverless Postgres 19, no cache or WebSockets resource; app cluster with scale to zero off, scheduler on, one background process `php artisan queue:work --tries=0 --timeout=60`; custom variables `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER` (all `database`), `APP_DEBUG=false`, and the three `PIXELFORGE_*` entries (set by the user); deploy commands `php artisan migrate --force` and `php artisan pixelforge:refresh-pricing`. The user chose to fast-forward `main` to the feature branch and deploy `main`.
- The first build failed: the starter kit's `package-lock.json` lacked `react` (a dependency of the optional `@laravel/multiplex`), and the npm on Laravel Cloud (11.20) refuses an out-of-sync lock file. The lock file was regenerated with that npm version; only the `react` entry was added.
- Smoke-tested in production with the real API and webhooks: `[succeed]` settled by webhook in 11 s (charged `$0.082575000`), `[duplicate]` succeeded once (`$0.059037500`), `[slow]` succeeded after ~85 s (`$0.062546875`), `[fail]` failed with Pixelforge's message, `[blocked]` failed at once ("Pixelforge rejected this prompt."), `[overloaded]` failed as busy after the retries; every charge below its estimate; the history page updated live and stopped polling when nothing was unfinished.
- CI (requested by the user 2026-12-01): `.github/workflows/tests.yml` runs Pest on a Postgres 18 service with pcov coverage on pull requests and pushes to `main`; it builds the assets first (pages render through the Vite manifest) and fails below 90% line coverage (96.2% at the time).

### Phase 6 implemented — 2026-12-02
- `users.is_admin` (not fillable, defaults to `false` on the model too, so a user created in the same request is not an admin), the `view-admin-report` Gate, and `app:make-admin {email}` (fails for an unknown email).
- `provider_usage_days` (CHECK `>= 0` on every count and the cost) and `pixelforge:sync-usage`, every 10 minutes without overlapping (lock expires after 2 minutes): one `GET /v1/usage` for the last 92 UTC days ending today, upserted by date. `synced_at` is taken **before** the call, so a generation that completes while the call is in flight makes its day "awaiting sync" rather than a mismatch. A provider error or an unreadable answer keeps the previous copy (the latter logged as critical).
- `GET /admin/report` (`Admin\ReportController@index`, `can:view-admin-report`, `ShowReportRequest`): default range is the last 30 UTC days ending today; either end may be omitted; end ≥ start and span ≤ 92 days are checked on the resolved range. `BuildAdminReport` reads `generations` (succeeded, grouped by UTC date of `completed_at` and user) in one query, plus one each for the users, the usage days in range, and the latest sync time; amounts are exact (`Money::toExactAmount()`, 9 decimals); days and reconciliation rows are newest first; users within a day by name, then id.
- Reconciliation lists the days on which either side has activity; a day with nothing on our side and nothing (or no row) on Pixelforge's is left out — the spec did not say which days to list, and 30 rows of zeros hid the ones that matter. A day only Pixelforge has activity on is shown (as a mismatch). `usageSyncedAt` is the latest `synced_at`.
- Shared prop `auth.can.viewAdminReport`; the main navigation moved into `useMainNavItems()` (used by the sidebar and the header layout) and shows "Report" to admins only.
- The report's date form submits with `preserveState`, so a rejected range keeps the typed dates and shows the error (found in the smoke test: without it the page remounted from the previous range and the error was lost).
- Smoke-tested in Sail against the real API: a non-admin gets 403 and no "Report" link; after `app:make-admin` the link appears and the report shows 4 local generations, spend `$0.301331250` = cost `$0.241065000` × 1.25; `pixelforge:sync-usage` stored 92 days; the local day shows "Mismatch" (Pixelforge counts 10 generations / `$0.592350000` for the local key, ours 4 — the local database was reset during earlier phases), which is the expected honest result; an end before the start shows "The end date must be on or after the start date."
- Review fixes (two review passes, Laravel and simplification; applied with the user's approval 2026-12-02):
  - A rejected range redirects back to the report the admin came from, or to the default report when there is none (a typed or bookmarked URL used to land on an unrelated page and lose the error). On a full page load the error comes from the page's `errors` prop, so it is shown there too. Empty dates fall back to the default range (`nullable`); a range error goes on the field the admin filled in.
  - `synced_at` is taken in whole seconds and a day is "awaiting sync" when our last completion is at or after it, so a completion in the same second as the sync is not a false mismatch.
  - A usage answer that lists a day twice is unreadable (`InvalidProviderData`, previous copy kept) instead of a database error in the upsert.
  - The sync time is shown in UTC like every other date on the page.
  - The longest report range is `pixelforge.usage.sync_days` (92): a separate `report.max_days` could drift from the window that has provider data.
  - Day totals are computed once and reused by the reconciliation; `ReportTotals` became `ReportFigures` (matching the TypeScript type) with `zero()`; the token sum uses `TokenUsage::FIELDS`; the page lists its three money columns once.
  - Tests: a shared `scheduledEvent()` helper replaces three copies; the shared-prop test moved to `SharedPropsTest`; new cases for the redirect targets, empty dates, the same-second sync, a duplicated day, an empty usage answer, re-running `app:make-admin`, and users with the same name.
- Tests: `Admin/ReportTest`, `Admin/MakeAdminTest`, `Pixelforge/SyncUsageTest`, additions to `SharedPropsTest` and `MoneyTest`.
- Deployed 2026-12-01 (`64fe6fb`). The first production sync showed a mismatch for 2026-12-01 — Pixelforge 10 generations / `$0.592350000`, ours 3 / `$0.163327500` — because production and local development shared one API key (`GET /v1/usage` is per key, and the docs ask for one key per environment). The user gave production a new key with its own webhook URL and secret, and wiped production's test data (`TRUNCATE generations, credit_entries, webhook_events, provider_usage_days, sessions`; users kept). Production smoke after that: a `[succeed]` generation settled by webhook in 30 s (charged `$0.062593750`, cost `$0.050075000`); after `pixelforge:sync-usage` the day shows Match — 1 / 1 generations, 1,592 / 1,592 tokens, `$0.050075000` on both sides. The admin is `admin@example.com` (made with `app:make-admin`).

### Phase 7 implemented — 2026-12-02
- Opening-balance migration: one `adjustment` ("opening balance before credits") per user whose ledger sum is negative, bringing it to zero; `down()` does nothing. A generation still in flight at deploy time is charged after the adjustment and can leave its owner slightly below zero.
- `User::availableBalance()` is the ledger sum; open holds are negative entries, so held money is already taken out. No cached column.
- `POST /credits` (`Credit\CreditPurchaseController@store`, `StoreCreditPurchaseRequest`: `purchase_id` required uuid) → `BuyCredits`: one pack of `pixelforge.credits.pack_usd` (`5.00`) inserted with `insertOrIgnore` on `idempotency_key`; a repeat (or another user replaying the id) inserts nothing and gets the same redirect back with the toast "Added $5.0000 to your balance."
- `CreateGeneration` rejects a submission when the available balance is below the worst-case estimate ("Not enough credits — this needs up to $X.", on `prompt`, checked under the user row lock after the per-user cap) and inserts a `hold` of minus the estimate in the same transaction.
- `ReleaseHold` is the one shared release step, called by `ApplyGenerationUpdate` on every transition to `succeeded` / `failed` and by `FailGeneration`: a `release` of exactly minus the hold row, only if a hold exists and no release does. A confirming generation keeps its hold until reconcile settles it.
- `app:audit-ledger` invariant 3: a final generation with an unreleased hold, a release that does not cancel its hold, and a release without a hold are each reported.
- Both generation pages get `balance` (rounded down); a `CreditBalance` component shows it with the "Buy credits" button (new `purchase_id` from `lib/uuid.ts` on mount and after each purchase; submits with `preserveState`, so a prompt being typed survives). The generate page disables submit with "Not enough credits — this needs up to $X" by comparing the exact strings (`lib/money.ts`, BigInt — a comparison, not money arithmetic). The history page polls `balance` with the cards.
- Tests: `Credit/BuyCreditsTest`, `Credit/BalanceEnforcementTest`, `Credit/OpeningBalanceMigrationTest`, hold cases in `Generation/ApplyGenerationUpdateTest` (including the three app-failure overrides) and invariant 3 in `Credit/AuditLedgerTest`; `UserFactory::withCredits()`, `GenerationFactory::held()`; `StoreGenerationTest` users now have credits (465 passing).
- Smoke-tested in Sail against the real API: the generate page shows `$0.0000` with submit disabled and the hint; "Buy credits" added `$5.0000` while keeping the typed prompt; `[succeed]` held `$0.086306250` (balance `$4.9136`), and after `pixelforge:reconcile` it was charged `$0.065590625` with the hold released (balance `$4.9344`, exact `4.934409375`); `[blocked]` held and released `$0.086312500` at once; the history page updated the balance by polling; `app:audit-ledger` consistent; the migration added one adjustment for the local user with earlier charges.
- Fixed on the generate page (both since Phase 2, found in this smoke test): the debounced price refresh is skipped while the form is being sent and once the page is gone. Before, `form.reset()` after a submit scheduled a refresh that ran on the history page and put `?characters=…&size=…` into its URL, and a submit made within 300 ms of typing was cancelled by the refresh's visit — no generation, no message. A refresh skipped while sending is made after any submit that did not succeed. Smoke: an immediate submit after typing creates the generation and lands on a clean `/generations`.
- Review fixes: `purchase_id` comes from `lib/uuid.ts` (`crypto.getRandomValues`), because `crypto.randomUUID()` is missing over plain HTTP from a non-localhost host and broke both pages. `ApplyGenerationUpdate` logs a warning when a charge has no open hold ("Charge posted without an open hold.") or exceeds it ("Charge exceeds its hold."), so a balance below zero can be traced; `Generation::openHold()` is shared with `ReleaseHold`. The generate page clears a stale prompt error when the balance changes and hides its own "Not enough credits" hint while the server's error is shown. Test cleanup: `EXAMPLE_ESTIMATE` in `tests/Pest.php`, `ledgerOf()` returns every entry in order, so a duplicate release would fail (467 passing). Smoke: a too-long prompt submitted right after typing was rejected and the price was then re-estimated for it; "Buy credits" added `$5.0000` (a v4 `purchase_id` in the ledger), kept the prompt and cleared its error; an immediate `[blocked]` submit landed on a clean `/generations` with its hold held and released; `app:audit-ledger` consistent.
- Code-review fixes (`/code-review`, applied with the user's approval 2026-12-02):
  - The generate page's price refresh also reloads `balance` and `activeCount`, so a hold released or a generation finished while the page is open re-enables submit without a manual reload (before, a stale balance kept the button disabled).
  - Buying credits clears only a "Not enough credits" prompt error (`CreditBalance` emits `purchased`); a balance change no longer wipes a length, limit, or prices error from the last submission.
  - `BuyCredits` refuses a `purchase_id` already used by another entry (another user's purchase) with a `purchase_id` validation error and no toast, instead of "Added $5.0000" with nothing added; the page then takes a new id. This replaces "another user replaying the id … gets the same redirect back with the toast" above.
- Deployed 2026-12-02 (`f91652b`, PR #3). Production smoke in the browser with two ordinary users created by the user: `/admin/report` gives 403 and no "Report" link; `[succeed]` held `$0.0864`, settled by webhook in 20 s and charged `$0.0615` (balance `$4.7331` → `$4.6717`); `[blocked]` failed in 2 s, not charged, hold released; "Buy credits" added `$5.0000` with the toast; a user with `$0.0000` sees submit disabled with the hint, a forced submit is refused by the server ("Not enough credits — this needs up to $0.0864.", prompt kept), and "Buy credits" then clears that error and enables submit; the history page updated by polling; no console errors; `app:audit-ledger` (run by the user) consistent.

### Closed — 2026-12-02
- Testing Strategy lists `ApplyGenerationUpdateTest` and `CreditEntryTest` as Feature tests, where they live (both need the database); what they cover is unchanged.
- Moved to `.ai/specs/implemented/`.
