# Execution Plans (`.ai/runs/`)

Write an execution plan here before a long autonomous run so the work can be resumed after an interruption. Plans are agent tracking artifacts, **not specs** — design lives in `.ai/specs/`.

## Rules

- Create `.ai/runs/{YYYY-MM-DD}-{slug}.md` as the first step of the run.
- Flip a Progress checkbox immediately after each step lands; append the commit SHA.
- To resume, open the plan and continue from the first unchecked box.
- Keep finished plans in the repo as a historical record.

## Template

```markdown
# Execution Plan — <Title>

**Slug:** <slug>
**Branch:** <branch>
**Date:** <YYYY-MM-DD>
**Source spec:** <path in .ai/specs/ or "none">

## Goal
## Scope
## Non-goals
## Risks

## Implementation Plan
### Phase 1: <name>
- 1.1 <step>

## Progress
> Convention: `- [ ]` pending, `- [x]` done. Append ` — <commit sha>` when a step lands.
### Phase 1: <name>
- [ ] 1.1 <step>

## Changelog
```
