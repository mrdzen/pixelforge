# Agent Skills

Skills are executable workflows for AI agents. Each skill is a folder with a `SKILL.md` plus optional bundled resources. `.ai/skills/` is the source of truth; `.claude/skills/` and `.codex/skills/` only hold symlinks created by the install script.

## Structure

```
.ai/skills/
├── README.md
├── tiers.json              # tier manifest (single source of truth)
├── tiers.schema.json       # JSON Schema for tiers.json
└── <skill>/
    ├── SKILL.md            # required: YAML frontmatter + instructions
    ├── scripts/            # optional: deterministic executable code
    ├── references/         # optional: docs loaded on demand
    └── assets/             # optional: templates and output files
```

## SKILL.md Format

```markdown
---
name: skill-name
description: What the skill does and when to use it. Include trigger words and domain terms.
---

Instructions for the agent.
```

Use only `name` and `description` in the frontmatter. `name` must equal the folder name.

## Available Skills

| Skill | Tier | Use it when |
|-------|------|-------------|
| `review-gate` | core | Gating your own work before "done"; answering "is this ready to merge / ship?" |
| `check-and-commit` | core | Running all verification gates, then committing |
| `spec-writing` | core | Planning a non-trivial feature or reviewing a spec |
| `create-agents-md` | core | Writing or refactoring `AGENTS.md` and `.ai/docs/*.md` guides |
| `skill-creator` | core | Adding or changing a skill |

## Tiers

Skill descriptions are loaded into every session, so only the `core` tier is installed by default. Put rarely used skills into an opt-in tier (for example `automation`, `security`, `migration`) by adding a new key under `tiers` in `tiers.json`. Every skill folder must belong to exactly one tier.

## Installation

Requires `jq`.

```bash
sh .ai/scripts/install-skills.sh                    # default tiers (core)
sh .ai/scripts/install-skills.sh --with automation  # default + extra tiers
sh .ai/scripts/install-skills.sh --tiers core       # exactly these tiers
sh .ai/scripts/install-skills.sh --all              # every tier
sh .ai/scripts/install-skills.sh --list             # show tiers and what is installed
sh .ai/scripts/install-skills.sh --validate         # check tiers.json against folders on disk
sh .ai/scripts/install-skills.sh --clean            # remove all skill symlinks
```

Re-running is idempotent: links for skills that are no longer selected are removed. Invoke a skill with `/<skill-name>` in Claude Code or `$<skill-name>` in Codex.

## Codex MCP Server

`.ai/scripts/codex-mcp-server.mjs` (Node, no dependencies) wraps the Codex CLI in a read-only sandbox. Tools: `codex_review_spec` (the optional cross-validation step of `spec-writing`) and `codex_ask` (free-form second opinion).

- Requires the Codex CLI on PATH and `codex login`. The model comes from the Codex CLI config; override it with `CODEX_MODEL`.
- Claude Code: register it by copying the `codex` entry of `.mcp.json.example` into your `.mcp.json` (git-ignored), then check with `claude mcp list`.
- Codex: `.codex/config.toml` registers it for the project.
- Without the MCP server, run the same calls from a shell: `node .ai/scripts/codex-mcp-server.mjs review <spec_path> [focus]`.

## Adding a Skill

Follow `.ai/skills/skill-creator/SKILL.md`.
