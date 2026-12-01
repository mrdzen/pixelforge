# [Title]

## TLDR

- **What**: [What is being built — 1–2 sentences]
- **Why**: [Primary goal / value]
- **Scope**: [Feature 1], [Feature 2]
- **Out of scope**: [What this spec deliberately does not cover]

## Open Questions *(skeleton only — delete once the answers are recorded in Design Decisions)*

> Add when a critical decision cannot be inferred from the brief, at most 5 per round. **Stop and wait for answers before designing.**

- **Q1**: [e.g. "Should a project be owned by a single user, with no team sharing?"]
  → Recommended: [e.g. "Yes — single owner; sharing is a separate spec."]
- **Q2**: [e.g. "Should this replace the existing export rather than coexist with it?"]
  → Recommended: [e.g. "Yes — one export path, the old one is removed in Phase 2."]

## Assumptions *(if any)*

> Defaults taken without asking because a wrong guess would change one section, not the design. Part of the skeleton — the user overrules them at the Open Questions gate.

- [e.g. "Project names are unique per owner, not globally."]
- [e.g. "Deleting a project is a hard delete; no trash or restore."]

---

## Problem Statement

[The pain point or gap this solves, and for whom.]

## Proposed Solution

[High-level approach and how it addresses the problem.]

### Design Decisions

| Decision | Rationale | Alternative rejected |
|----------|-----------|----------------------|
| [Choice] | [Why] | [What else was considered] |

## User Stories *(if a user-facing behavior changes)*

> Real actors only — delete this section for a purely technical change. Give each story 1–3 acceptance criteria that state observable behavior; do not restate rows of the Authorization or Validation tables. Number `AC-n` once across the whole spec and never reuse a number, even after a criterion is removed.

- **[User]** wants to **[action]** so that **[benefit]**
  - **AC-1**: Given [starting state], when [action], then [observable outcome].
  - **AC-2**: Given [...], when [...], then [...].

## Data Models

### [Model] → `[table]`

| Column | Type | Constraints |
|--------|------|-------------|
| `id` | bigint | PK |
| `user_id` | FK → `users` | indexed, `onDelete` cascade |

Relations, casts, enums: [...]

## Routes & Page Contracts

| Method | URI | Route name | Controller@action | Authorization | Response |
|--------|-----|------------|-------------------|---------------|----------|
| GET | `/projects` | `projects.index` | `ProjectController@index` | `viewAny` | Inertia `projects/Index` |
| POST | `/projects` | `projects.store` | `ProjectController@store` | `create` | redirect → `projects.show` |

### Page `[domain/Name]` props

```ts
{
  // exact shape the controller sends
}
```

### Validation rules

| Request | Field | Rules |
|---------|-------|-------|
| `StoreProjectRequest` | `name` | `required|string|max:120` |

## Authorization

| Ability | Who is allowed | Enforced in |
|---------|----------------|-------------|
| `update` | owner | `ProjectPolicy@update` |

## UI/UX *(if pages or components change)*

[Pages, components, and the states each one handles: loading, empty, validation error, forbidden, not found.]

## Background Work *(if any)*

[Jobs, events, notifications; retry and idempotency behavior.]

## Migration & Compatibility *(if the schema or existing data changes)*

[Schema changes, backfill, whether it is safe on a populated table, rollback.]

## Risks & Impact Review *(if any)*

Use this format for every explicit risk:

#### [Risk title]
- **Scenario**: [What goes wrong and under what conditions]
- **Severity**: Critical / High / Medium / Low
- **Affected area**: [Routes, pages, data]
- **Mitigation**: [How the design addresses it]
- **Residual risk**: [What remains and why it is acceptable]

## Phasing

### Phase 1: [Name] (AC-1, AC-2)
1. [Testable step — app works and tests pass after it]
2. [Step]

### Phase 2: [Name] (AC-3)
1. [Step]

## Testing Strategy

- Feature: [`TestName` — happy path (AC-1) / validation / guest / forbidden]
- Unit: [Action or logic under test]

## Changelog

### [YYYY-MM-DD]
- Initial specification
