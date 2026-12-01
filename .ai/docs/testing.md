# Testing — Agent Guidelines

Use this guide when writing or fixing tests under `tests/`. New tests use Pest syntax (`it()` / `test()`, `expect()`); the starter kit's own tests are PHPUnit classes, which Pest also runs. There is no JS test runner.

## Always

1. **MUST add a feature test for every endpoint** covering: happy path, validation failure, guest access, and access by a user without permission.
2. **MUST assert Inertia responses with `assertInertia()`** — check `component('<domain>/<Page>')` and the props the page depends on (`has`, `where`).
3. **MUST assert writes at the database level** (`assertDatabaseHas/Missing`) plus the redirect and flash/session errors.
4. **MUST create data with factories** inside each test; use `RefreshDatabase`.
5. **MUST fake side effects** — `Queue::fake()`, `Mail::fake()`, `Notification::fake()`, `Http::fake()`, `Storage::fake()`, `Event::fake()` — and assert on them.
6. **MUST unit-test Actions with branching logic** directly, without HTTP.
7. **MUST freeze time** with `travelTo()` when behavior depends on dates.
8. **MUST reproduce a bug with a failing test first**, then fix it.

## Ask First

- Ask before adding browser/E2E tooling (Pest browser plugin, Dusk, Playwright) or a JS unit-test runner.
- Ask before changing `phpunit.xml`, the test database driver, or CI test configuration.
- Ask before writing tests that call real external services.

## Never

- Never depend on seeders, existing rows, or test execution order.
- Never skip, delete, or loosen a failing test without a written reason and user approval.
- Never use `sleep()` or real network calls in tests.
- Never assert against large HTML or whole-prop snapshots when a targeted assertion works.

## Validation Commands

```bash
vendor/bin/sail artisan test --filter=<TestName>   # tests run on Postgres inside Sail (`vendor/bin/sail up -d` first)
vendor/bin/sail artisan test
vendor/bin/sail artisan test --parallel
```

## Cross-Reference

- **What to test on the server**: `.ai/docs/backend.md`
- **Page prop contracts**: `.ai/docs/frontend.md`
