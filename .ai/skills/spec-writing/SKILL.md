---
name: spec-writing
description: Write or review a specification for a PixelForge feature before any code is written. Use when planning a non-trivial feature, schema change, or architecture change, when asked to "write a spec", "draft a spec", "plan this feature", or to review/audit an existing spec in .ai/specs/.
---

# Spec Writing & Review

Design the change on paper first: a spec in `.ai/specs/` that a human reviews before implementation. Review as a staff engineer — simplest design that solves the problem, standard Laravel/Inertia mechanisms over custom ones.

## Workflow

1. **Load context**: Read the user's brief, the guides the root Task Router maps to the affected areas, related specs in `.ai/specs/`, and `.ai/lessons.md`.
2. **Initialize**: Create `.ai/specs/{YYYY-MM-DD}-{kebab-title}.md`.
3. **Skeleton first**: Write only the TLDR plus 2–3 key sections. Do not write the full spec in one pass.
4. **Open Questions gate (hard stop)**: Scan the brief for critical unknowns — decisions where a wrong guess would force rewriting large parts of the spec (data ownership, scope boundary, who may do what, replace vs coexist). If any exist, list them as `Q1`, `Q2`, … right after the TLDR, each short and answerable (yes/no or multiple choice). **Present the skeleton and stop until the user answers.**
   - **Recommend an answer**: follow every question with `→ Recommended: …` and word the question so that "yes" accepts the recommendation.
   - **Facts are yours, decisions are the user's**: never ask what the code, guides, existing specs, or `.ai/lessons.md` can answer — look it up first. Never answer a decision yourself and move on.
   - **Independent questions only**: a question whose answer depends on another still-open question belongs to the next round, not this one.
   - **At most 5 questions per round**: rank them by how much of the spec a wrong guess would rewrite and ask the top ones; the rest wait for the next round. A long list gets skimmed, and the questions that matter get a careless answer.
   - **Assume the rest in the open**: for an unknown that is not critical (a wrong guess changes one section, not the design), pick the default and list it under `## Assumptions` in the skeleton so the user can overrule it at the gate. Never move a critical unknown there to avoid asking.
5. **Iterate**: Apply the answers and record each one as a row in Design Decisions (the rejected option goes in "Alternative rejected") — the answer is the reason the design looks the way it does, and it is lost if the block is simply deleted. Update any assumption the user overruled, then delete the Open Questions block. Repeat the gate only for new unknowns.
6. **Design**: Fill in the template (`references/spec-template.md`): data models, routes and page contracts, authorization, UI states. Delete every section that does not apply to this change, heading included — never leave "N/A" or a placeholder, because an empty section costs the reviewer attention and hides the ones that matter.
   - **Acceptance criteria**: give every user story 1–3 criteria `AC-n` in Given/When/Then form. They are the definition of done that `review-gate` later checks the code against, so each must describe behavior a test can observe. Write stories only for real actors; a purely technical change has no User Stories section and no ACs.
7. **Phase it**: Break delivery into Phases (stories) and Steps (testable tasks). Every step must leave the app working with tests green. Name the ACs each phase delivers in its heading, and reference each AC from the test that proves it in Testing Strategy.
8. **Review**: Apply the heuristics below and fix what they uncover.
9. **Cross-validate with Codex (optional)**: For a spec that changes authorization, the schema of a populated table, or an Ask First area of the root `AGENTS.md`, that has 3+ phases, or when the user asks for a cross-check, get a second opinion: call the `codex_review_spec` MCP tool (or the shell command when the tool is not available), triage the findings, and record the outcome in the Changelog. Follow `references/codex-cross-validation.md`. When Codex is unavailable, skip the step and say so.
10. **Finalize**: Add the initial `## Changelog` entry and present the spec for approval. Do not start implementing until the user approves.

## Review Heuristics

1. **Architectural diff**: Does the spec spend its words on what is unique, or on restating standard CRUD? Cut the noise.
2. **Standard mechanisms**: Form Requests, Policies, Actions, Resources, queued Jobs, `useForm` — or is it inventing a substitute? Flag every custom mechanism that duplicates a framework one.
3. **Authorization**: Is there an explicit rule for every action — who can view, create, update, delete — and where it is enforced?
4. **Prop contract**: For each page, is the exact prop shape listed, and does it expose only what the page needs?
5. **Data integrity**: Transactions for multi-write operations, foreign keys with `onDelete` behavior, uniqueness rules, behavior on concurrent edits.
6. **Migration safety**: Can the migration run on a populated table without downtime? Is there a backfill, and is the change reversible?
7. **Failure paths**: What does the user see on validation error, forbidden access, missing record, and a failed external call or job?
8. **Phasing**: Is each phase independently shippable and testable?
9. **Test plan**: Are the feature tests named, including authorization and validation failures?
10. **Traceability**: Does every `AC-n` appear in exactly one phase heading and in at least one named test? An AC with no phase will not be built; an AC with no test cannot be checked.

## Reviewing an Existing Spec

Produce:

```markdown
# Spec Review: {Spec Title}

## Summary
{1-3 sentences: what the spec proposes and its overall health}

## Findings
### Critical
{Missing authorization, data-loss risk, data exposed through props}
### High
{Missing phasing, unsafe migration, custom mechanism replacing a framework one, acceptance criterion with no phase or test}
### Medium
{Missing failure scenarios, vague contracts, spec bloat}
### Low
{Wording, structure, nits}

## Verdict
{Ready for implementation / Needs changes}
```

## After Implementation

- Add a dated `## Changelog` entry per implemented phase.
- **Never edit the spec to match the code on your own.** When the implementation differs from the spec, either fix the code or stop and ask the user to accept the deviation; once accepted, update the spec and record what changed and why in the Changelog. The spec is what the user approved — silently rewriting it removes the only reference the code can be checked against.
- When all phases are complete, move the file to `.ai/specs/implemented/` with `git mv` (rules: `.ai/specs/AGENTS.md`).

## Reference Materials

- [Specification Template](references/spec-template.md)
- [Codex Cross-Validation](references/codex-cross-validation.md) — optional second opinion from Codex: how to run it, triage rules, Changelog entry
- [Specs folder rules](../../specs/AGENTS.md)
- [Root AGENTS.md](../../../AGENTS.md)
