# Codex Cross-Validation (optional step)

Get an independent second opinion on a spec from Codex before presenting it for approval. Optional: skip it for small specs or when Codex is unavailable, and say that it was skipped; when it runs, record the outcome in the spec.

## When to use

- Specs that change authorization rules, the schema of a populated table, or anything under Ask First in the root `AGENTS.md` (auth, session, middleware, shared Inertia props, new JSON endpoints).
- Specs with three or more phases, or with a design trade-off the Review step left unresolved.
- Whenever the user asks for a cross-check.

## How to run

Run it after the Review step, on a spec that has no open `Open Questions` block. The call runs Codex in a read-only sandbox over the repository and takes a few minutes.

### Through MCP (preferred)

When the `codex` MCP server is registered (`.mcp.json`, see `.ai/skills/README.md`), call the tool:

```text
codex_review_spec({ "spec_path": ".ai/specs/2026-12-01-project-sharing.md", "focus": "authorization and migration safety" })
```

`focus` is optional. For a free-form question use `codex_ask({ "prompt": "…" })`.

### From the shell

When the MCP tool is not available in the current harness, run the same review through the same script. Give the command a 10-minute timeout or run it in the background:

```bash
node .ai/scripts/codex-mcp-server.mjs review .ai/specs/<file>.md "optional focus"
node .ai/scripts/codex-mcp-server.mjs ask "free-form question"
```

Requirements: Node, Codex CLI installed and logged in (`codex login status`). The model comes from the Codex CLI config; override it with `CODEX_MODEL`.

The result is Markdown: Summary, Findings by severity, Open Questions, Verdict.

## Triage rules

1. Check every finding against the spec and the rule it cites. Codex is a reviewer, not an authority: a finding is accepted only when the cited rule or code actually says what Codex claims.
2. **Accept** a finding → fix the spec section. **Reject** a finding → write one line why (wrong rule, out of scope, already covered).
3. An accepted Critical or High finding blocks Finalize: do not present the spec for approval until it is fixed.
4. An accepted finding that changes a decision the user already made at the Open Questions gate is not yours to apply — bring it to the user.
5. Open Questions from Codex: answer the factual ones yourself from the code and guides; the ones that are decisions go into the spec's `Open Questions` block and through the normal gate with the user.
6. Never let Codex edit the spec or the repository; apply changes yourself.

## Recording the outcome

Append to the spec Changelog:

```markdown
### Cross-validation — Codex — {YYYY-MM-DD}
- **Verdict**: Ready for implementation / Needs changes
- **Accepted**: {n} — {one line per accepted finding: section → fix}
- **Rejected**: {n} — {one line per rejected finding: why}
- **New open questions**: {list or none}
```

When presenting the spec for approval, tell the user the cross-validation ran and what it changed.
