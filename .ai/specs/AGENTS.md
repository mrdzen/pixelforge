# Specs Folder — Agent Guidelines

Check `.ai/specs/` before changing a feature; create or update a spec when the change is non-trivial.

## Always

- Create a spec for a new feature, a schema change, or an architecture change touching multiple files.
- Update the existing spec when changing routes, data models, permissions, or user-visible workflows.
- Name files `{YYYY-MM-DD}-{kebab-title}.md` (example: `2026-12-01-project-sharing.md`).
- Start from `.ai/skills/spec-writing/references/spec-template.md` and follow the `spec-writing` skill, including its Open Questions gate.
- Keep the spec and the code in agreement: when they differ, fix the code, or get the user's approval for the deviation and then update the spec. Add a `## Changelog` entry after every implemented phase.
- Record the outcome of the optional Codex cross-validation in the Changelog whenever it was run (format: `.ai/skills/spec-writing/references/codex-cross-validation.md`).
- Move a spec to `implemented/` with `git mv` once all phases are complete, and fix cross-references.

## Ask First

- Ask before moving a spec to `implemented/` when completion evidence (tests, deploy) is incomplete.
- Ask before changing the directory taxonomy or renaming existing specs.

## Never

- Never start implementing while a spec still contains an unanswered `Open Questions` block.
- Never leave stale routes, models, or assumptions in an updated spec.
- Never rewrite a spec to match the code without the user's approval of the deviation.
- Never write a spec for a small bug fix, typo, or isolated one-file refactor.

## Validation Commands

```bash
find .ai/specs -maxdepth 2 -name '*.md' -print
grep -rln "## Open Questions" .ai/specs --include='*.md'
```

## Lifecycle

| State | Location |
|-------|----------|
| Draft, in progress, partially implemented | `.ai/specs/` |
| Fully implemented | `.ai/specs/implemented/` |
