# Local Smoke Testing — Agent Guidelines

Use this guide to click through the running app in Sail after each implementation phase, between the `review-gate` run and the hand-off to the user.

## Always

1. **MUST smoke-test every phase that changes user-visible or Pixelforge-facing behavior** before handing the phase back — tests fake Pixelforge and never render a page in a browser, so they do not prove the app works.
2. **MUST run the app in Sail** (`./vendor/bin/sail ...`) — the local `.env` points at the `pgsql` container, so host `php artisan` commands that touch the database fail.
3. **MUST walk the phase's ACs as a user would**: open each new or changed page, submit each new form, and confirm the result in the UI **and** in the database (`sail artisan tinker`).
4. **MUST drive provider outcomes with Pixelforge's test prompts** (`[succeed]`, `[blocked]`, `[overloaded]`, `[fail]`, `[slow]`, `[duplicate]`) instead of waiting for real failures.
5. **MUST run a queue worker** while smoke-testing anything that dispatches a job, and stop it afterwards.
6. **MUST use the test account `smoke@pixelforge.test` / `password`**; create it with tinker after a reset. Never use real credentials.
7. **MUST report the smoke test as a table** (scenario → observed result) in the phase hand-off, and list anything not exercised by hand.
8. **MUST close the browser tabs and stop the worker** when done.

## Ask First

- Ask before `sail artisan migrate:fresh` or any other command that wipes the local database.
- Ask before smoke scenarios that use many real Pixelforge calls (the account has a 500-per-day limit); a phase normally needs fewer than 10.

## Never

- Never put the Pixelforge API key or webhook secret in chat, URLs, screenshots, or committed files.
- Never treat a smoke test as a replacement for automated tests — every behavior it checks still needs a test.
- Never "fix" a smoke failure by changing data by hand; find the cause in code or report it.

## Validation Commands

```bash
./vendor/bin/sail up -d                              # app on http://localhost:8010, Postgres on 54329
./vendor/bin/sail artisan migrate                    # apply new migrations
./vendor/bin/sail artisan pixelforge:refresh-pricing # real pricing into the cache (the page needs it)
./vendor/bin/sail artisan queue:work --tries=0 -v    # run in the background; stop when done
composer test:pgsql                                  # the suite on Postgres inside Sail
```

## Running a Smoke Test

1. Start Sail, migrate, refresh pricing, and start the worker (commands above).
2. Make sure the test user exists: `sail artisan tinker --execute='App\Models\User::firstOrCreate(["email"=>"smoke@pixelforge.test"],["name"=>"Smoke Test","password"=>"password","email_verified_at"=>now()]);'`
3. Sign in at http://localhost:8010/login and exercise the phase's scenarios.
4. Check each outcome in the UI and in the database.
5. Report, then clean up (stop the worker, close tabs).

## Browser Automation Notes

- When synthetic keyboard input or clicks from the browser extension do not reach the page, set values with `form_input` and trigger buttons from page JavaScript (`element.click()`, then `dispatchEvent(new Event('input', { bubbles: true }))` for `v-model`). Say in the report which controls were not clicked by hand.
- reka-ui selects open on `pointerdown`, not `click`; a synthetic click does not open them.
- Until webhooks and reconcile exist (Phase 3), accepted generations stay `queued` locally and count toward the 3-per-user limit and the provider slot gate; reset the local database (Ask First) when they block further scenarios.

## Cross-Reference

- **Automated tests**: `.ai/docs/testing.md`
- **Phase gate**: `.ai/skills/review-gate/SKILL.md`
