---
name: skill-creator
description: Create a new agent skill or improve an existing one under .ai/skills/ in PixelForge. Use when the user asks to "create a skill", "add a skill", "turn this workflow into a skill", or to fix a skill that triggers at the wrong time or gives poor results. Covers skill anatomy, frontmatter, progressive disclosure, tier assignment, and installation.
---

# Skill Creator

Package a repeatable workflow as a skill: a folder with a `SKILL.md` that an agent loads on demand.

## When a Skill Is the Right Tool

| When you have | Put it in |
|---------------|-----------|
| A multi-step **process** run on request (review, release, scaffold a feature) | a skill |
| A **rule** that must hold on every task | `AGENTS.md` or `.ai/docs/*.md` (`create-agents-md` skill) |
| A one-time **mistake to avoid** | `.ai/lessons.md` |
| A **design** for one feature | `.ai/specs/` (`spec-writing` skill) |

## Anatomy

```
.ai/skills/<skill-name>/
├── SKILL.md          # required
├── scripts/          # optional: deterministic code the agent executes
├── references/       # optional: docs read only when needed
└── assets/           # optional: templates and files used in output
```

Do not add README, CHANGELOG, or install notes to a skill — only what the agent needs to do the work.

## Progressive Disclosure

| Level | What | When it is loaded | Budget |
|-------|------|-------------------|--------|
| 1 | `name` + `description` | Every session | ~100 words |
| 2 | `SKILL.md` body | When the skill triggers | under ~500 lines |
| 3 | `scripts/`, `references/`, `assets/` | On demand | unlimited |

Keep the body lean: move long checklists, templates, and variant-specific detail into `references/` and link to them from the body with a note on when to read each.

## Workflow

### 1. Understand the use

Collect 2–3 concrete requests that should trigger the skill and what a good result looks like for each. Ask the user if this is unclear.

### 2. Decide the degree of freedom

- **Text instructions** — many valid approaches, judgment needed.
- **Pseudocode / parameterized steps** — a preferred pattern exists.
- **A script in `scripts/`** — the operation is fragile and must be deterministic.

### 3. Write `SKILL.md`

```markdown
---
name: my-skill
description: <What it does AND when to use it. Include trigger phrases and domain terms.>
---

# My Skill

<One or two sentences: what this skill accomplishes.>

## Arguments
- `{arg}` (required) — <meaning>

## Workflow
### 1. <step>
<imperative instructions>

### 2. <step with a gate>
<the check that must pass before continuing>

## Output
<what to report back>
```

Rules:

- Frontmatter has only `name` and `description`. `name` is kebab-case and equals the folder name.
- The `description` is the **only** trigger mechanism — state what the skill does, when to use it, and the phrases a user would say. "When to use" text in the body is useless for triggering.
- Write the body in the imperative. Explain *why* for non-obvious rules. Include only what the agent does not already know.
- Add explicit gates ("do not continue until …") wherever skipping a check would cause damage.
- Reference project commands exactly as they exist; mark unverified ones `TODO(scaffold)`.

### 4. Register and install

1. Add the folder name to exactly one tier in `.ai/skills/tiers.json` (`core` only for daily-driver skills; otherwise create or use an opt-in tier).
2. Add a row to the Available Skills table in `.ai/skills/README.md`.
3. Add a Task Router row in root `AGENTS.md` if agents should reach the skill from a task description.
4. Run:

```bash
sh .ai/scripts/install-skills.sh --validate
sh .ai/scripts/install-skills.sh
```

### 5. Test and iterate

Run the skill on the real requests from step 1. Wherever the agent hesitated, guessed, or went wrong, tighten the instruction or move the step into a script. Repeat until the results are right.
