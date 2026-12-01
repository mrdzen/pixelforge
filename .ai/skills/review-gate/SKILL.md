---
name: review-gate
description: Merge-readiness gate for PixelForge (Laravel + Vue + Inertia). Runs the mandatory verification gate (Pint, PHPStan, Vite+ check, vue-tsc, PHP tests, Vite build) and checks the diff against the project checklist for security, architecture, conventions, and test coverage, ending in an Approve / Request changes verdict. Use as the self-review step before declaring work "done", or when asked "is this ready to merge / ship?", "run the review gate", or "does this pass the gate?". Not for general bug-hunting review of a diff or PR — use /code-review for that.
---

# Review Gate

Review changes against the rules in `AGENTS.md` and `.ai/docs/`, run the verification gate, and produce categorized, actionable findings.

## Workflow

1. **Scope**: List changed files (`git diff --stat <base>...HEAD` or the working tree). Classify each by layer: route, controller, Form Request, Action, Policy, model, migration, Resource, job, Vue page, component, composable, type, test, config.
2. **Gather context**: Read the guides the Task Router maps to the touched layers, any active spec in `.ai/specs/`, and `.ai/lessons.md`.
3. **Verification gate (MANDATORY)**: Run every gate below and record the real result.
4. **Checklist**: Apply every applicable item in `references/review-checklist.md`. Record violations with severity, `file:line`, and a concrete fix.
5. **Test coverage**: Confirm each changed behavior has a test. For gaps, name the exact test cases to add.
6. **Contract check**: When props, routes, or shared data change, verify both sides — controller/Resource and the Vue page/type — agree.
7. **Spec conformance**: When the change implements a spec that has acceptance criteria (`AC-n`), follow Spec Conformance below. Skip this step when there is no spec or it has no ACs.
8. **Output**: Produce the report in the format below.

## Verification Gate (MANDATORY)

Never say "ready to merge", "done", or "CI will pass" without running these and seeing them pass.

| # | Command | Checks | If it fails |
|---|---------|--------|-------------|
| 1 | `vendor/bin/pint --test` | PHP code style | Run `vendor/bin/pint --dirty`, re-check |
| 2 | `vendor/bin/phpstan analyse --memory-limit=512M` | PHP static analysis (Larastan, level 7) | Fix the types; do not add a baseline or ignore |
| 3 | `npm run check` | Vite+ check: oxlint + formatting | Run `npm run check:fix`, fix the rest |
| 4 | `npm run types:check` | TypeScript / Vue types | Fix types; do not add `any` or `@ts-ignore` |
| 5 | `vendor/bin/sail artisan test` | PHP unit + feature tests, on Postgres (needs `vendor/bin/sail up -d`) | Fix the code or the test; never skip |
| 6 | `npm run build` | Vite production build | Fix build errors |

Rules:

- Run 1–4 in parallel, then 5 and 6.
- **Every failure is a finding** — "pre-existing", "flaky", and "not my code" are not reasons to ignore it. Fix it or report it as a blocker.
- **Evidence required** — the report must show the actual PASS/FAIL of each gate. If a gate could not run (tool missing, app not bootable), report `NOT RUN` with the reason; never report it as passing.

## Spec Conformance

Check the code against the spec, not the spec against the code. Take the ACs of the phases this change delivers (later phases are out of scope, not missing) and give each a status backed by evidence:

| Status | Criteria | Action |
|--------|----------|--------|
| `covered` | The behavior is implemented and a passing test proves it — cite the test | None |
| `missing` | Not implemented, or implemented with no test that would fail without it | High finding |
| `contradicts` | The code behaves differently from what the AC states | High finding |

Then scan the diff for `unrequested` behavior — anything user-visible that no AC, contract table, or task instruction asks for — and report each as a High finding.

Rules:

- **A checked-off step is not evidence** — read the test and confirm it asserts the outcome in the AC's "then".
- **Do not resolve a finding by editing the spec.** The fix is in the code, or the user accepts the deviation and the spec gets a Changelog entry (`spec-writing` → After Implementation). Until one of those happens the verdict is Request changes.

## Severity

| Severity | Criteria | Action |
|----------|----------|--------|
| **Critical** | Security hole, data leak through props, missing authorization, data loss, destructive migration | Blocks merge |
| **High** | Architecture violation, missing validation, missing tests for changed behavior, N+1 on a list page | Blocks merge |
| **Medium** | Convention violation, suboptimal pattern, missing loading/error state | Should fix |
| **Low** | Style, naming, small improvements | Optional |

## Output Format

```markdown
# Code Review: {change description}

## Summary
{1-3 sentences: what the change does and the overall assessment}

## Verification

| Gate | Status | Notes |
|------|--------|-------|
| `vendor/bin/pint --test` | PASS/FAIL/NOT RUN | |
| `vendor/bin/phpstan analyse --memory-limit=512M` | PASS/FAIL/NOT RUN | |
| `npm run check` | PASS/FAIL/NOT RUN | |
| `npm run types:check` | PASS/FAIL/NOT RUN | |
| `vendor/bin/sail artisan test` | PASS/FAIL/NOT RUN | |
| `npm run build` | PASS/FAIL/NOT RUN | |

## Findings

### Critical
### High
### Medium
### Low
{Each finding: `file:line` — problem — fix. Write "None" for an empty level.}

## Test Coverage
{Covered behaviors; missing test cases to add}

## Spec Conformance
{Omit when there is no spec with ACs.}

| AC | Status | Evidence |
|----|--------|----------|
| AC-1 | covered / missing / contradicts | test name or `file:line` |

Unrequested: {behavior in the diff that the spec does not ask for, or "None"}

## Verdict
{Approve / Request changes — one sentence why}
```

## After the Review

- If the review uncovered a mistake an agent is likely to repeat, append a lesson to `.ai/lessons.md`.
- If the same finding shows up across reviews, add a rule to the matching guide in `.ai/docs/` and an item to `references/review-checklist.md`.
