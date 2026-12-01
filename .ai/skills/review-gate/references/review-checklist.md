# Review Checklist

Apply the sections that match the changed files. Each unchecked item is a finding at the severity shown.

## 1. Security & Data Exposure

- [ ] **Critical** — Every route is behind the right middleware (`auth`, `verified`, `can:`) and every controller action is authorized by a Policy.
- [ ] **Critical** — Records are scoped to the current user/owner; no lookup by raw ID without an ownership check.
- [ ] **Critical** — Inertia props contain only the fields the page needs; no whole models, hidden attributes, tokens, or other users' data.
- [ ] **Critical** — Writes use `$request->validated()`; no `$request->all()`, no `$guarded = []` with unvalidated input.
- [ ] **Critical** — No raw SQL built from user input; no `v-html` with unsanitized content.
- [ ] **Critical** — No secrets, `.env`, or credentials in the diff.
- [ ] **High** — File uploads validate type and size and are stored through `Storage`, not under `public/` directly.

## 2. Backend Architecture

- [ ] **High** — Controllers are resourceful and thin; multi-step logic lives in an Action.
- [ ] **High** — Every write has a Form Request with rules and `authorize()`.
- [ ] **High** — Multi-write operations run inside `DB::transaction()`.
- [ ] **High** — No N+1: relations used in the response are eager-loaded; lists are paginated.
- [ ] **Medium** — GET returns `Inertia::render()`; writes return a redirect with a flash message.
- [ ] **Medium** — `env()` is used only in `config/`.
- [ ] **Medium** — Fixed value sets are backed enums cast on the model.
- [ ] **Medium** — Slow or external work is in a queued, idempotent Job.

## 3. Database

- [ ] **Critical** — No edits to already-merged migrations; no dropped/renamed columns without an approved spec.
- [ ] **High** — New foreign keys have constraints and an explicit `onDelete` behavior; columns used in `where`/`orderBy` are indexed.
- [ ] **Medium** — Factory and `casts()` are updated together with the migration.
- [ ] **Medium** — Migration is safe to run on a populated table (defaults or nullable for new columns).

## 4. Frontend

- [ ] **High** — Navigation and mutations go through Inertia (`<Link>`, `router`, `useForm`); no raw `axios`/`fetch`.
- [ ] **High** — Page prop types match what the controller/Resource sends.
- [ ] **High** — No `any`, `@ts-ignore`, or disabled lint rules added to silence errors.
- [ ] **Medium** — Forms show `form.errors` per field and disable submit while `form.processing`.
- [ ] **Medium** — URLs come from route helpers, not hard-coded strings.
- [ ] **Medium** — Page has `<Head>` and uses the standard layout pattern.
- [ ] **Medium** — Loading, empty, and error states exist for lists and deferred props.
- [ ] **Medium** — Inputs have labels; icon-only buttons have `aria-label`.
- [ ] **Low** — Existing `components/ui` primitives are reused instead of duplicated.

## 5. Tests

- [ ] **High** — Each changed endpoint has happy-path, validation-failure, guest, and forbidden-user tests.
- [ ] **High** — Inertia pages are asserted with `assertInertia()` (component + key props).
- [ ] **High** — No test was skipped, deleted, or weakened to pass.
- [ ] **Medium** — Side effects are faked and asserted (`Queue`, `Mail`, `Http`, `Storage`).
- [ ] **Medium** — Tests build their own data with factories; no dependency on seeders or order.

## 6. Scope & Hygiene

- [ ] **High** — Every in-scope `AC-n` of the active spec is `covered` (see Spec Conformance in `SKILL.md`); without a spec, the diff matches the task.
- [ ] **High** — No unrequested behavior and no unrelated refactors.
- [ ] **High** — New dependencies were approved by the user.
- [ ] **Medium** — The related spec in `.ai/specs/` has a changelog entry for the phase, and any change to its content was accepted by the user.
- [ ] **Low** — No debug leftovers (`dd()`, `dump()`, `console.log`, commented-out code).
