# PixelForge

Image generation on top of the Pixelforge API, billed per generation at the provider's exact cost plus 25%, from a prepaid credit balance.

**Live:** https://pixelforge-production-fmuiu5.laravel.cloud (Laravel Cloud, deployed from `main`)

- Anyone can register and try it. "Buy credits" is free.
- Admin report: https://pixelforge-production-fmuiu5.laravel.cloud/admin/report. Admin login: `admin@example.com`; ask the owner for the password.

Laravel 13 monolith, Vue 3 + TypeScript pages through Inertia, Postgres, Pest. Built from the official Laravel Vue starter kit.

## What it does

- **Generate**: a prompt, size, quality, and up to 4 reference images. The page shows the worst-case price before you submit.
- **History**: your generations, with status, estimated and actual cost, and the image. It updates live while anything is unfinished.
- **Credits**: "Buy credits" adds a $5 pack (no real payments). A submission is refused when the balance is below its worst-case price.
- **Admin report** (`/admin/report`): spend, provider cost, and profit per UTC day and user, reconciled against Pixelforge's own usage data.

## Where to start reading

The whole design is in one spec: [`.ai/specs/implemented/2026-12-01-image-generation-billing.md`](.ai/specs/implemented/2026-12-01-image-generation-billing.md). It holds the acceptance criteria (AC-1…AC-18), the data model, the lifecycle, the risks, and a changelog of every phase and review.

| Path | What it holds |
|------|---------------|
| `app/Actions/Generation/` | The lifecycle: `CreateGeneration` (estimate + hold), `ApplyGenerationUpdate` (every status transition, exact charge), `FailGeneration`, `ReconcileGenerations` |
| `app/Actions/Credit/` | `BuyCredits` (idempotent per `purchase_id`), `ReleaseHold` |
| `app/Actions/Webhook/`, `app/Http/Middleware/VerifyPixelforgeSignature.php` | Signed, deduplicated webhooks |
| `app/Jobs/SubmitGeneration.php` | Sends a generation to Pixelforge: slot gate, backoff, deadline |
| `app/Services/Pixelforge/` | HTTP client, pricing cache, `PricingCalculator` |
| `app/Support/Money.php` | Money as integer nanodollars; no floats anywhere |
| `app/Console/Commands/` | Scheduled pricing refresh, reconcile, usage sync; `app:audit-ledger`, `app:make-admin` |
| `resources/js/pages/` | Inertia pages: `generations/Create`, `generations/Index`, `admin/report/Index` |
| `tests/Feature/` | Pest tests on Postgres, grouped by domain |

## Key decisions

- **Exact money.** Amounts are integer nanodollars (`bigint`). The 25% markup rounds up to the nanodollar, and balances are shown rounded down.
- **Append-only ledger.** `credit_entries` holds `purchase`, `hold`, `release`, `charge`, and `adjustment` rows; the balance is their sum. Unique keys stop a double charge or a double release, a CHECK constraint enforces each type's sign, and updates and deletes throw.
- **Hold, then charge.** Submitting holds the worst-case estimate under a row lock on the user. A final status releases the hold, and a success charges the exact cost computed from the reported token usage.
- **The provider is unreliable by assumption.** Webhooks are verified (HMAC, ±5 min) and deduplicated. A scheduled reconcile completes generations whose webhooks never arrived. A create call that timed out is never failed until a full scan proves Pixelforge never created it.
- **Audit.** `php artisan app:audit-ledger` is a read-only check that charges match generations and every final hold is released.

## Running it locally

Needs Docker (Sail) and a Pixelforge API key.

```bash
composer install && npm install
cp .env.example .env            # set PIXELFORGE_API_KEY and PIXELFORGE_WEBHOOK_SECRET
vendor/bin/sail up -d           # app on http://localhost (APP_PORT), Postgres on 5432 (FORWARD_DB_PORT)
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate
vendor/bin/sail artisan pixelforge:refresh-pricing   # the generate page needs cached prices
vendor/bin/sail artisan queue:work                   # submissions run on the queue
npm run dev
```

Without a public webhook URL, generations complete through `vendor/bin/sail artisan pixelforge:reconcile` (scheduled every minute in production).

To steer the provider's outcome, start a prompt with one of Pixelforge's test tags: `[succeed]`, `[fail]`, `[blocked]`, `[overloaded]`, `[slow]`, or `[duplicate]`.

To make a user an admin: `php artisan app:make-admin you@example.com`.

## Tests and checks

```bash
vendor/bin/sail artisan test                    # Pest on Postgres
vendor/bin/pint --test                          # PHP style
vendor/bin/phpstan analyse --memory-limit=512M  # Larastan, level 7
npm run check && npm run types:check            # oxlint + formatting, vue-tsc
```

CI (`.github/workflows/tests.yml`) runs the suite on Postgres with coverage for every pull request and push to `main`, and fails below 90% line coverage.

## Built with AI agents

The repository also holds the agent harness used to build it: `AGENTS.md` (rules and the task router; `CLAUDE.md` imports it), guides in `.ai/docs/`, skills in `.ai/skills/`, and lessons in `.ai/lessons.md`. To link the skills after cloning, run `sh .ai/scripts/install-skills.sh` (it needs `jq`). Details are in `.ai/skills/README.md`.
