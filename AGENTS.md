# PixelForge — Agent Guidelines

Build PixelForge as a Laravel monolith with a Vue 3 frontend served through Inertia: the server owns routing, validation, and authorization; Vue pages render props and submit forms.

## Always

- Match the task against the Task Router below before research or coding; read **every** matching guide.
- Read `.ai/lessons.md` at the start of a session and check `.ai/specs/` for an existing spec before changing a feature.
- Write a spec first for non-trivial work (3+ steps, new feature, schema or architecture change) — use the `spec-writing` skill. Skip specs for small fixes.
- Keep controllers thin: validate with a Form Request, authorize with a Policy, delegate multi-step logic to an Action class, return `Inertia::render()` or a redirect.
- Shape every Inertia prop explicitly (API Resource or explicit array) — props are fully visible to the browser.
- Use Inertia for all page navigation and mutations (`<Link>`, `router`, `useForm`) and generated route helpers for URLs.
- Write Vue components as `<script setup lang="ts">` with typed `defineProps`.
- Cover every behavior change with a test; an endpoint needs happy-path, validation-failure, and authorization-failure cases.
- Preserve existing behavior unless the user or a spec asks for a change; keep diffs minimal and focused.
- Run the relevant Validation Commands before declaring work done and report the actual PASS/FAIL of each.
- After a correction from the user, append a lesson to `.ai/lessons.md` (format is in that file).

## Ask First

- Ask before adding or upgrading a Composer or npm dependency.
- Ask before reducing scope, changing architecture, or deviating from an approved spec.
- Ask before editing a migration that has already been merged, or running destructive database commands (`migrate:fresh`, `migrate:reset`, `db:wipe`).
- Ask before changing auth, session, middleware stack, shared Inertia props (`HandleInertiaRequests`), or enabling SSR.
- Ask before adding JSON API endpoints, a client-side store (Pinia), or a second UI component library.
- Ask before changing CI, deployment, queue/cache drivers, or anything in `.env.example`.
- Ask before running generators that rewrite `AGENTS.md` / `CLAUDE.md` (for example `php artisan boost:install`).

## Never

- Never call `env()` outside `config/*.php`; read configuration through `config()`.
- Never pass `$request->all()` into `create()`/`update()`/`fill()`; use `$request->validated()`.
- Never send whole Eloquent models, hidden attributes, or secrets as Inertia props.
- Never rely on client-side checks for authorization or validation; the server is the only authority.
- Never fetch page data or submit forms with raw `axios`/`fetch` in Vue pages.
- Never render untrusted content with `v-html`.
- Never interpolate user input into raw SQL.
- Never edit `vendor/`, `node_modules/`, `public/build/`, or generated route/type files by hand (Wayfinder output: `resources/js/actions/`, `resources/js/routes/`, `resources/js/wayfinder/`).
- Never commit `.env`, credentials, tokens, or private keys.
- Never skip, delete, or weaken a failing test to get a green run.

## Validation Commands

Choose the smallest relevant set for the change. `composer ci:check` runs them all except the build.

```bash
vendor/bin/pint --dirty                         # PHP code style on changed files
vendor/bin/phpstan analyse --memory-limit=512M  # PHP static analysis (Larastan, level 7); a cold run needs more than 128M
vendor/bin/sail artisan test                    # PHP unit + feature tests (Pest) on Postgres; needs `vendor/bin/sail up -d`
npm run check                                   # Vite+ check: oxlint + formatting (`npm run check:fix` fixes)
npm run types:check                             # TypeScript / Vue type check (vue-tsc)
npm run build                                   # Vite production build
```

## Task Router — Where to Find Detailed Guidance

A single task often matches several rows — read all of them before starting.

| Task | Guide |
|------|-------|
| Routes, controllers, Form Requests, Actions, Policies, Eloquent models, migrations, jobs, Inertia responses and props | `.ai/docs/backend.md` |
| Vue pages, components, layouts, composables, `useForm`, `<Link>`, shared props, TypeScript types, Tailwind/UI primitives | `.ai/docs/frontend.md` |
| Writing or fixing tests, Inertia assertions, factories, fakes | `.ai/docs/testing.md` |
| Planning a feature, writing or reviewing a spec | `.ai/skills/spec-writing/SKILL.md` + `.ai/specs/AGENTS.md` |
| Cross-validating a spec with Codex (`codex_review_spec`, optional second opinion) | `.ai/skills/spec-writing/references/codex-cross-validation.md` |
| Gating your own diff before "done"; "is this ready to merge / ship?" | `.ai/skills/review-gate/SKILL.md` |
| Clicking through the running app after a phase; Sail, queue worker, Pixelforge test prompts, smoke test account | `.ai/docs/smoke-testing.md` |
| Verifying the branch end to end, then committing | `.ai/skills/check-and-commit/SKILL.md` |
| Long autonomous run that must be resumable | `.ai/runs/README.md` |
| Adding or rewriting an `AGENTS.md` or a guide in `.ai/docs/` | `.ai/skills/create-agents-md/SKILL.md` |
| Adding or changing a skill, skill tiers, install script | `.ai/skills/skill-creator/SKILL.md` + `.ai/skills/README.md` |

## Conventions — Where Code Goes

| When you add | Put it in |
|--------------|-----------|
| HTTP entry point | `routes/web.php` → `app/Http/Controllers/<Domain>/<Name>Controller.php` |
| Input validation + request authorization | `app/Http/Requests/<Domain>/<Verb><Noun>Request.php` |
| Business operation (multi-step or reused) | `app/Actions/<Domain>/<Verb><Noun>.php` with a single `handle()` method |
| Authorization rule | `app/Policies/<Model>Policy.php` |
| Prop / response shaping | `app/Http/Resources/<Model>Resource.php` |
| Slow or external work | `app/Jobs/` (queued, idempotent) |
| Schema change | new file in `database/migrations/` + matching factory update |
| Inertia page | `resources/js/pages/<domain>/<Name>.vue` |
| Reusable component / layout / composable / type | `resources/js/components/`, `layouts/`, `composables/`, `types/` |
| PHP test | `tests/Feature/<Domain>/` (HTTP) or `tests/Unit/` (pure logic) |

Naming: singular `PascalCase` models, plural `snake_case` tables, `PascalCase.vue` components, `useThing.ts` composables, `domain.action` route names (`projects.store`).

## Workflow

1. **Route the task** through the Task Router and read the guides.
2. **Spec-first** for non-trivial work; stop at the Open Questions gate until the user answers. Optionally cross-validate the finished spec with Codex before asking for approval.
3. **Implement in phases**, each leaving the app working and tested.
4. **Gate**: run the `review-gate` skill on your own diff before saying "done".
5. **Smoke-test** the phase in the running app (`.ai/docs/smoke-testing.md`) and include the results in the hand-off.
6. **Learn**: record corrections in `.ai/lessons.md`; promote recurring lessons into the relevant guide.

Skills live in `.ai/skills/` (source of truth) and are linked into `.claude/skills/` and `.codex/skills/` by `sh .ai/scripts/install-skills.sh`.
