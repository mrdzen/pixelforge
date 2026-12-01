# Backend (Laravel + Inertia server side) — Agent Guidelines

Use this guide for anything under `app/`, `routes/`, `database/`, and `config/`.

## Always

1. **MUST keep controllers resourceful and thin** — only `index/create/store/show/edit/update/destroy`; any other verb gets its own (invokable) controller.
2. **MUST validate every write with a Form Request** and read input only through `$request->validated()`.
3. **MUST authorize every action** through a Policy (`authorize()` in the Form Request, `Gate::authorize()` in the controller, or `can` route middleware).
4. **MUST move multi-step or reused logic into an Action** (`app/Actions/<Domain>/<Verb><Noun>.php`, one `handle()` method); wrap multi-write operations in `DB::transaction()`.
5. **MUST answer GET with `Inertia::render('<domain>/<Page>', [...])`** and every write with a redirect (`to_route()` / `back()`) plus a flash message — never return JSON to an Inertia form.
6. **MUST shape props explicitly** via an API Resource or a hand-built array; paginate lists with `->paginate()->withQueryString()`.
7. **MUST keep `HandleInertiaRequests::share()` small** — only data every page needs (auth user summary, flash, permissions); wrap expensive values in closures.
8. **MUST defer expensive props** with `Inertia::defer()` / `Inertia::optional()` instead of slowing the first paint.
9. **MUST eager-load relations** used by the response; keep `Model::shouldBeStrict(! app()->isProduction())` enabled so lazy loading fails in tests.
10. **MUST change schema only through a new migration** with foreign keys and indexes declared, and update the model's factory and `casts()` in the same change.
11. **MUST use backed enums** for fixed value sets and cast them on the model.
12. **MUST push slow or external work to a queued Job** that is idempotent and safe to retry.

## Ask First

- Ask before adding a Composer package or a new service provider.
- Ask before editing a merged migration, dropping/renaming a column, or running `migrate:fresh` / `db:wipe`.
- Ask before adding JSON API routes, webhooks, or a second auth guard.
- Ask before changing middleware order, shared props, or session/cache/queue drivers.

## Never

- Never call `env()` outside `config/`.
- Never put business logic in route closures, Blade/Vue-facing Resources, or model `boot()` hooks that hide side effects.
- Never use `$guarded = []` together with unvalidated input, or `$request->all()` in a write.
- Never return a model with `$hidden`-worthy fields (passwords, tokens, internal flags) in props.
- Never build SQL by string interpolation; use bindings or the query builder.
- Never query inside a loop when one eager-loaded query will do.

## Validation Commands

```bash
vendor/bin/pint --dirty
vendor/bin/sail artisan test --filter=<TestName>
php artisan route:list --except-vendor
php artisan migrate --pretend
```

## Adding a CRUD Resource

1. Create the migration, model (with `casts()`), and factory: `php artisan make:model <Name> -mf`.
2. Create the Policy (`make:policy <Name>Policy --model=<Name>`) and fill every ability.
3. Create Form Requests for `store` and `update` with rules and `authorize()`.
4. Create Actions for writes that do more than one thing.
5. Create the Resource that defines exactly which fields reach the browser.
6. Create the controller and register it with `Route::resource()` under the right middleware group.
7. Create the Vue pages (see `.ai/docs/frontend.md`).
8. Write feature tests (see `.ai/docs/testing.md`) and run the Validation Commands.

## Cross-Reference

- **Vue pages and forms**: `.ai/docs/frontend.md`
- **Tests**: `.ai/docs/testing.md`
