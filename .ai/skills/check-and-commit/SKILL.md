---
name: check-and-commit
description: Verify the PixelForge branch end to end (Pint, PHPStan, Vite+ check, vue-tsc, PHP tests, Vite build), fix straightforward failures, and commit only when every gate is green. Use when the user asks to check the branch, make CI-style verification pass, or "check and commit" / "verify and commit" / "commit if green".
---

# Check And Commit

Verify the working tree with the same gates as the `review-gate` skill and commit only if all of them pass.

## Workflow

### 1. Scope

- Read `git status --short` and `git diff --stat`.
- Read the guides the root Task Router maps to the touched files before fixing anything.
- Do not revert or reformat unrelated user changes.

### 2. Run the gates

Run in parallel:

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=512M
npm run check
npm run types:check
```

Then:

```bash
vendor/bin/sail artisan test   # on Postgres; start Sail with `vendor/bin/sail up -d`
npm run build
```

### 3. Fix failures

- Style: run `vendor/bin/pint --dirty`; run `npm run check:fix` and keep only the fixes in changed files.
- Types and tests: fix the root cause. Never add `any`, `@ts-ignore`, `->skip()`, or delete a test.
- Re-run the failed gate after each fix, then re-run every gate once at the end.
- If a failure is unrelated to the current change and fixing it would expand scope materially, stop and report the blocker — do not commit.

### 4. Commit (gate: all green)

Commit only when every gate passed in the final run.

- Confirm `git status --short` lists only intended files; never stage `.env` or credentials.
- Review the final diff for debug leftovers (`dd()`, `dump()`, `console.log`).
- Create a new non-interactive commit with a message that says why the change was made. Do not amend unless asked.
- Push **only** when the user asked for it in the same request.

## Output

Report:

- each gate with its actual PASS/FAIL
- what was fixed
- the commit SHA and branch (and whether it was pushed)

If any gate still fails, report the exact blocker instead of committing.
