# Frontend (Vue 3 + Inertia client side) — Agent Guidelines

Use this guide for anything under `resources/js/` and `resources/css/`.

## Always

1. **MUST write components as `<script setup lang="ts">`** with typed `defineProps<{ ... }>()` and `defineEmits<{ ... }>()`.
2. **MUST mirror the server Resource in a TypeScript type** under `resources/js/types/` and reuse it across pages.
3. **MUST navigate with `<Link>` or `router.visit()`** — a plain `<a href>` to an internal page causes a full reload.
4. **MUST submit mutations with `useForm`** (`form.post/put/patch/delete`), render `form.errors.<field>` next to each field, and disable submit while `form.processing`.
5. **MUST build URLs with the generated route helpers** — `TODO(scaffold)`: Wayfinder imports or Ziggy `route()`, whichever the app ships.
6. **MUST set `<Head title="...">` on every page.**
7. **MUST follow the layout pattern the scaffold uses** (layout component in the template, or `defineOptions({ layout })`) — do not mix both.
8. **MUST treat the server as the source of truth** — keep only UI state (open/closed, active tab, draft input) in `ref`/`reactive`; refresh data with `router.reload({ only: [...] })`.
9. **MUST read shared data through a typed `usePage()`**; extract repeated access into a composable.
10. **MUST reuse primitives from `resources/js/components/ui/`** before creating a new component — `TODO(scaffold)`: shadcn-vue if the starter kit is used.
11. **MUST style with Tailwind utilities and theme tokens**, not hard-coded hex colors or inline styles.
12. **MUST keep UI accessible** — a `<label>` for every input, `aria-label` on icon-only buttons, visible focus states.

## Ask First

- Ask before adding an npm dependency, a global store (Pinia), or another UI/component library.
- Ask before changing `resources/js/app.ts`, the Vite config, or enabling SSR.
- Ask before introducing a new layout or changing navigation shared by all pages.

## Never

- Never load page data or submit forms with raw `axios`/`fetch`.
- Never hide or show actions as the only access control — the Policy on the server decides; the client only reflects permissions passed as props.
- Never use `v-html` with content that is not sanitized on the server.
- Never use `any` or `// @ts-ignore` to silence a type error.
- Never hard-code URLs or duplicate route paths as strings.
- Never edit generated route/type files or anything under `public/build/`.

## Validation Commands

```bash
npm run lint
npx vue-tsc --noEmit
npm run build
```

## Adding a Page

1. Confirm the controller action and the exact prop shape (see `.ai/docs/backend.md`).
2. Add or extend the prop type in `resources/js/types/`.
3. Create `resources/js/pages/<domain>/<Name>.vue` matching the name passed to `Inertia::render()`.
4. Add `<Head>` and wrap the content in the correct layout.
5. Build forms with `useForm`; wire loading, empty, and validation-error states.
6. Link to the page with `<Link>` and a route helper.
7. Add an Inertia assertion for the page to the feature test, then run the Validation Commands.

## Cross-Reference

- **Controllers, props, validation**: `.ai/docs/backend.md`
- **Tests**: `.ai/docs/testing.md`
