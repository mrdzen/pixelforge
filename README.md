# PixelForge

Laravel monolith with a Vue 3 frontend served through Inertia. Built on the official Laravel Vue starter kit (Laravel 13, Inertia, Vue 3, TypeScript, Tailwind 4, shadcn-vue, Wayfinder, Pest). The repository also holds the AI agent harness (rules, guides, and skills for Claude Code and Codex).

## Harness Setup

Do this once after cloning.

1. Install `jq` (the skill installer needs it):

   ```bash
   brew install jq        # macOS
   apt-get install jq     # Debian / Ubuntu
   ```

2. Link the skills into `.claude/skills/` and `.codex/skills/`:

   ```bash
   sh .ai/scripts/install-skills.sh
   ```

   The links are git-ignored, so every clone has to run this.

3. Check the result:

   ```bash
   sh .ai/scripts/install-skills.sh --list
   ```

4. Optional — let agents cross-check specs with Codex. Install the Codex CLI and run `codex login`, then register the project MCP server for Claude Code by creating `.mcp.json` (git-ignored) with the `codex` entry from `.mcp.json.example`:

   ```json
   {
     "mcpServers": {
       "codex": { "command": "node", "args": [".ai/scripts/codex-mcp-server.mjs"] }
     }
   }
   ```

   Check it with `claude mcp list`. Codex picks the server up from `.codex/config.toml`. Details: `.ai/skills/README.md`.

## After Changing Skills

Run these whenever you add, rename, or remove a skill, or edit `.ai/skills/tiers.json`:

```bash
sh .ai/scripts/install-skills.sh --validate   # manifest matches the folders on disk
sh .ai/scripts/install-skills.sh              # re-link; stale links are removed
```

Opt-in tiers are installed with `--with <tier>`; see `.ai/skills/README.md` for every option.

## Running the App

```bash
composer setup   # install, .env, key, migrate, build
composer dev     # server, queue worker, logs, Vite
```

## Running the Tests

The tests run on Postgres inside Sail, like production. Start Sail first; its Postgres container creates the `testing` database on first start.

```bash
vendor/bin/sail up -d
vendor/bin/sail artisan test   # or `composer test` for lint + PHPStan + tests
```

On GitHub, the `Tests` workflow (`.github/workflows/tests.yml`) runs the suite on Postgres with coverage for every pull request and push to `main`, and fails below 90% line coverage. The coverage table is in the run's summary.

## Laravel Boost (optional)

To use the Laravel Boost MCP server, install Laravel Boost, then add the `laravel-boost` entry from `.mcp.json.example` to your `.mcp.json` (git-ignored). With no `.mcp.json` yet, copy the whole example:

```bash
cp .mcp.json.example .mcp.json
```

Do not run `php artisan boost:install` without checking first: it rewrites `AGENTS.md` and `CLAUDE.md`.

## Working With the Harness

| Where | What it holds |
|-------|---------------|
| `AGENTS.md` | Rules, validation commands, and the Task Router. `CLAUDE.md` imports it. |
| `.ai/docs/` | Backend, frontend, and testing guides |
| `.ai/skills/` | Source of truth for skills |
| `.ai/scripts/` | Skill installer and the Codex MCP server for spec cross-validation |
| `.ai/specs/` | Feature specs; non-trivial work starts with one |
| `.ai/lessons.md` | Corrections from humans; agents read it at session start |
| `.ai/runs/` | State for long, resumable agent runs |

Skills are invoked as `/<skill-name>` in Claude Code and `$<skill-name>` in Codex:

| Skill | Use it for |
|-------|------------|
| `spec-writing` | Planning a non-trivial feature before any code |
| `review-gate` | Gating a diff before "done"; "is this ready to merge?" |
| `check-and-commit` | Running every verification gate, then committing |
| `create-agents-md` | Writing or refactoring `AGENTS.md` and `.ai/docs/` guides |
| `skill-creator` | Adding or changing a skill |

`review-gate` checks a diff against the project rules and runs the gates. For a general bug-hunting review, use Claude Code's built-in `/code-review`.
