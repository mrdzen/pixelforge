---
name: create-agents-md
description: Create or rewrite AGENTS.md files and .ai/docs guides for PixelForge. Use when adding a guide for a new subsystem or domain, refactoring an existing AGENTS.md, or when rules are written descriptively instead of prescriptively. Enforces the Always / Ask First / Never / Validation Commands structure, MUST-style rules, checklists, and Task Router updates.
---

# Create AGENTS.md

Write instruction sets for coding agents, not documentation. Every sentence must tell the agent what to DO, what to ASK about, what NEVER to do, or how to VALIDATE.

## Where the File Goes

| When you need | Create |
|---------------|--------|
| Rules for a cross-cutting layer (backend, frontend, testing, a new domain reference) | `.ai/docs/<topic>.md` |
| Rules that apply only inside one directory subtree | `<dir>/AGENTS.md` next to the code |
| A global rule every task must follow | a bullet in root `AGENTS.md` (keep the root under 150 lines) |

## Required Structure

Every guide MUST contain these four headings, in this order, with these exact names:

| Section | Content |
|---------|---------|
| `## Always` | Defaults and MUST / MUST NOT rules applied without asking. The bulk of the content. |
| `## Ask First` | Decisions that need human approval (scope, contracts, dependencies, infra). Phrase: `Ask before …`. |
| `## Never` | Hard prohibitions. Phrase: `Never …` — no "MUST NOT" prefix; the heading carries the force. |
| `## Validation Commands` | Real, copy-pasteable commands that prove the relevant path works. |

Other sections (checklists, decision tables, cross-references) go **alongside** these, never instead of them.

## Template

````markdown
# {Name} — Agent Guidelines

{One imperative line: "Use this guide for X."}

## Always

1. **MUST {verb} …** — {rationale or consequence}
2. **MUST NOT {verb} …** — {what to do instead}

## Ask First

- Ask before {scope-changing decision}.

## Never

- Never {prohibited action}.

## Validation Commands

```bash
{real command}
```

## Adding a New {Thing}

1. {Imperative step}
2. {Imperative step}
3. {Verification step}

## Cross-Reference

- **{Topic}**: `path/to/guide.md`
````

## Minimums by Size

| File size | `Always` rules | `Ask First` | `Never` | Validation commands |
|-----------|----------------|-------------|---------|---------------------|
| Small (< 80 lines) | 3+ | 1+ | 2+ | 1+ |
| Medium (80–150) | 5+ | 2+ | 3+ | 2+ |
| Large (150+) | 8+ | 2+ | 4+ | 2+ |

When a prohibition fits several sections, choose the strictest: `Never` > `Ask First` > `Always`.

## Tone Rules

Start every section with an imperative verb (`Use`, `Add`, `Create`, `Configure`), a condition (`When you need X, do Y`), or a constraint (`MUST`, `Never`). Never open with "This module provides…", "This document describes…", or "X is a Y that…".

| Descriptive (bad) | Prescriptive (good) |
|-------------------|---------------------|
| "Form Requests handle validation in Laravel" | "**MUST validate every write with a Form Request** and read input through `$request->validated()`" |
| "Inertia supports partial reloads" | "Refresh data with `router.reload({ only: [...] })` instead of a full visit" |
| Table column "Description" | Table column "When to use" / "When to modify" / "Copy from" |
| "MUST follow best practices" | A concrete, checkable rule naming the file, function, or pattern |

## Content Rules

- Use numbered steps for procedures; end each checklist with a verification step.
- Include code only for contracts and patterns (3–5 lines); never implementation walkthroughs.
- Use only commands that exist in the project. Mark an unverified command with `TODO(scaffold)` rather than inventing one.
- Pick one authoritative file per topic; elsewhere, link to it instead of duplicating.

## After Writing

1. Verify the headings: `grep -nE '^## (Always|Ask First|Never|Validation Commands)$' <file>` returns exactly four lines in order.
2. Re-read every section opener and table header against the Tone Rules.
3. Run each validation command once to confirm it exists and works.
4. Add or update the row in the root `AGENTS.md` Task Router — describe the **tasks** (verbs, class names, function names an agent would search for), not just the topic name.
