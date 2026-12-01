#!/usr/bin/env node
// Codex as an independent, read-only reviewer for this repository. No dependencies.
//
// Two ways to run it:
//   MCP server (stdio, JSON-RPC 2.0, newline-delimited) — no arguments; wired through .mcp.json.
//     Tools: codex_review_spec, codex_ask
//   CLI — the same calls from a shell, for harnesses without the MCP server:
//     node .ai/scripts/codex-mcp-server.mjs review <spec_path> [focus]
//     node .ai/scripts/codex-mcp-server.mjs ask <prompt>
//
// Requirements: Codex CLI on PATH and `codex login` done.
// Env: CODEX_BIN (default "codex"), CODEX_MODEL (default: the model from the Codex CLI config),
//      CODEX_TIMEOUT_MS (default 900000).

import { spawn } from "node:child_process";
import { access, mkdtemp, readFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, isAbsolute, join, relative, resolve } from "node:path";
import { createInterface } from "node:readline";
import { fileURLToPath } from "node:url";

const REPO_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "..", "..");
const CODEX_BIN = process.env.CODEX_BIN ?? "codex";
const DEFAULT_MODEL = process.env.CODEX_MODEL?.trim() || null;
const TIMEOUT_MS = Number(process.env.CODEX_TIMEOUT_MS ?? 15 * 60 * 1000);
const SUPPORTED_PROTOCOLS = new Set(["2024-11-05", "2025-03-26", "2025-06-18"]);
const SERVER_INFO = { name: "pixelforge-codex", version: "1.0.0" };
const MODEL_HINT = "Codex model override (default: CODEX_MODEL, else the Codex CLI config)";

const TOOLS = [
  {
    name: "codex_review_spec",
    description:
      "Independent, read-only review of a specification from .ai/specs by Codex, checked against AGENTS.md, the .ai/docs guides, and the spec-writing review heuristics. Returns findings by severity (Critical/High/Medium/Low), open questions and a verdict. Optional cross-validation step of the spec-writing skill. Takes a few minutes.",
    inputSchema: {
      type: "object",
      properties: {
        spec_path: {
          type: "string",
          description:
            "Spec path relative to the repository root, e.g. .ai/specs/2026-12-01-project-sharing.md",
        },
        focus: {
          type: "string",
          description: "Optional focus for the review, e.g. 'authorization and migration safety'",
        },
        model: { type: "string", description: MODEL_HINT },
      },
      required: ["spec_path"],
      additionalProperties: false,
    },
  },
  {
    name: "codex_ask",
    description:
      "Ask Codex a free-form question about this repository in a read-only sandbox: a second opinion on a design, a diff, or a document. Returns Codex's final answer as text.",
    inputSchema: {
      type: "object",
      properties: {
        prompt: { type: "string", description: "The question or review request" },
        model: { type: "string", description: MODEL_HINT },
      },
      required: ["prompt"],
      additionalProperties: false,
    },
  },
];

const log = (...parts) => process.stderr.write(`[pixelforge-codex] ${parts.join(" ")}\n`);
const tail = (text, max = 1500) => (text.length > max ? `…${text.slice(-max)}` : text);

function reviewPrompt(specPath, focus) {
  return [
    "You are an independent reviewer for the PixelForge repository: a Laravel monolith with a Vue 3 frontend served through Inertia.",
    `Review the specification at \`${specPath}\`.`,
    "",
    "Read these files first and treat them as the rules the spec must satisfy:",
    "- `AGENTS.md` (Always / Ask First / Never boundaries, conventions, Task Router)",
    "- `.ai/docs/backend.md`, `.ai/docs/frontend.md`, `.ai/docs/testing.md` (the guides for the layers the spec touches)",
    "- `.ai/specs/AGENTS.md` (spec rules)",
    "- `.ai/skills/spec-writing/SKILL.md` (apply every item under Review Heuristics; severity examples are under Reviewing an Existing Spec)",
    "- `.ai/skills/spec-writing/references/spec-template.md` (expected structure; a section that does not apply is deleted, not a finding)",
    "- `.ai/lessons.md`",
    "Then read the existing code, migrations, and related specs the spec touches and check its claims against them.",
    "If code the spec refers to does not exist yet, review against the rules alone; code that the spec itself plans to create is not a finding.",
    "Do not modify any file. Do not run build, test, or database commands.",
    "",
    `Focus: ${focus?.trim() ? focus.trim() : "full review against every review heuristic"}.`,
    "",
    "Report in exactly this Markdown structure:",
    "# Codex Cross-Validation: <spec title>",
    "## Summary",
    "<2-3 sentences: what the spec proposes and its overall health>",
    "## Findings",
    "### Critical",
    "### High",
    "### Medium",
    "### Low",
    "Each finding: `- **<title>** — <what is wrong and which spec section> — <concrete fix>`. Omit empty severity sections.",
    "## Open Questions",
    "<decisions the spec leaves unresolved that only the product owner can make; one per line, or 'None'>",
    "## Verdict",
    "<Ready for implementation | Needs changes> — one sentence why",
    "",
    "Be concrete and cite the spec section for every finding. Prefer fewer, verified findings over speculation.",
  ].join("\n");
}

async function resolveSpecPath(specPath) {
  if (typeof specPath !== "string" || !specPath.trim()) throw new Error("spec_path is required");
  const absolute = isAbsolute(specPath) ? specPath : resolve(REPO_ROOT, specPath);
  const rel = relative(REPO_ROOT, absolute);
  if (rel.startsWith("..") || isAbsolute(rel))
    throw new Error(`spec_path must stay inside the repository: ${specPath}`);
  await access(absolute).catch(() => {
    throw new Error(`spec not found: ${rel}`);
  });
  return rel;
}

async function runCodex(prompt, model) {
  const workDir = await mkdtemp(join(tmpdir(), "pixelforge-codex-"));
  const lastMessage = join(workDir, "last-message.md");
  const args = [
    "exec",
    "--sandbox",
    "read-only",
    "--cd",
    REPO_ROOT,
    "--skip-git-repo-check",
    "--ephemeral",
    "--color",
    "never",
    ...(model ? ["--model", model] : []),
    "--output-last-message",
    lastMessage,
    "-",
  ];
  log(`running ${CODEX_BIN} exec (model ${model ?? "from Codex config"})`);
  try {
    return await new Promise((resolvePromise, rejectPromise) => {
      const child = spawn(CODEX_BIN, args, { cwd: REPO_ROOT, stdio: ["pipe", "pipe", "pipe"] });
      let stdout = "";
      let stderr = "";
      child.stdout.on("data", (chunk) => {
        stdout += chunk;
      });
      child.stderr.on("data", (chunk) => {
        stderr += chunk;
      });
      const timer = setTimeout(() => {
        child.kill("SIGTERM");
        rejectPromise(new Error(`codex exec timed out after ${TIMEOUT_MS} ms`));
      }, TIMEOUT_MS);
      child.on("error", (error) => {
        clearTimeout(timer);
        rejectPromise(new Error(`cannot start ${CODEX_BIN}: ${error.message}`));
      });
      child.on("close", async (code) => {
        clearTimeout(timer);
        const text = await readFile(lastMessage, "utf8").catch(() => "");
        if (text.trim()) {
          resolvePromise(text.trim());
          return;
        }
        const errors = stderr
          .split("\n")
          .filter((line) => /error/i.test(line) && !/rmcp::transport/.test(line))
          .join("\n");
        rejectPromise(
          new Error(
            `codex exec produced no answer (exit ${code}).\n${tail(errors || stderr)}\n${tail(stdout, 600)}`,
          ),
        );
      });
      child.stdin.on("error", () => {});
      child.stdin.end(prompt);
    });
  } finally {
    await rm(workDir, { recursive: true, force: true });
  }
}

async function callTool(name, args) {
  const model =
    typeof args.model === "string" && args.model.trim() ? args.model.trim() : DEFAULT_MODEL;
  if (name === "codex_review_spec") {
    const rel = await resolveSpecPath(args.spec_path);
    return runCodex(reviewPrompt(rel, args.focus), model);
  }
  if (name === "codex_ask") {
    if (typeof args.prompt !== "string" || !args.prompt.trim())
      throw new Error("prompt is required");
    return runCodex(args.prompt, model);
  }
  throw new Error(`unknown tool: ${name}`);
}

// --- CLI mode ----------------------------------------------------------------

async function runCli([command, ...rest]) {
  const usage =
    "Usage: node .ai/scripts/codex-mcp-server.mjs review <spec_path> [focus]\n" +
    "       node .ai/scripts/codex-mcp-server.mjs ask <prompt>\n" +
    "       node .ai/scripts/codex-mcp-server.mjs            (MCP server on stdio)";
  if (command === "--help" || command === "-h") {
    console.log(usage);
    return;
  }
  try {
    if (command === "review" && rest.length >= 1 && rest.length <= 2) {
      console.log(await callTool("codex_review_spec", { spec_path: rest[0], focus: rest[1] }));
    } else if (command === "ask" && rest.length === 1) {
      console.log(await callTool("codex_ask", { prompt: rest[0] }));
    } else {
      console.error(usage);
      process.exitCode = 2;
    }
  } catch (error) {
    console.error(`Error: ${error.message}`);
    process.exitCode = 1;
  }
}

// --- MCP mode ----------------------------------------------------------------

function runServer() {
  const send = (message) => process.stdout.write(`${JSON.stringify(message)}\n`);
  const reply = (id, result) => send({ jsonrpc: "2.0", id, result });
  const replyError = (id, code, message) =>
    send({ jsonrpc: "2.0", id, error: { code, message } });

  let inFlight = 0;
  let stdinClosed = false;

  async function handle(message) {
    const { id, method, params } = message ?? {};
    const isNotification = id === undefined || id === null;
    try {
      switch (method) {
        case "initialize": {
          const requested = params?.protocolVersion;
          const protocolVersion = SUPPORTED_PROTOCOLS.has(requested) ? requested : "2025-06-18";
          reply(id, {
            protocolVersion,
            capabilities: { tools: {} },
            serverInfo: SERVER_INFO,
            instructions:
              "Codex second-opinion reviewer for PixelForge. Use codex_review_spec for the optional cross-validation step of spec-writing; use codex_ask for any other read-only question. Calls take minutes.",
          });
          return;
        }
        case "notifications/initialized":
        case "notifications/cancelled":
          return;
        case "ping":
          reply(id, {});
          return;
        case "tools/list":
          reply(id, { tools: TOOLS });
          return;
        case "tools/call": {
          inFlight += 1;
          try {
            const text = await callTool(params?.name, params?.arguments ?? {});
            reply(id, { content: [{ type: "text", text }] });
          } catch (error) {
            reply(id, {
              content: [{ type: "text", text: `Error: ${error.message}` }],
              isError: true,
            });
          } finally {
            inFlight -= 1;
            if (stdinClosed && inFlight === 0) process.exit(0);
          }
          return;
        }
        default:
          if (!isNotification) replyError(id, -32601, `Method not found: ${method}`);
      }
    } catch (error) {
      if (!isNotification) replyError(id, -32603, error.message);
    }
  }

  const lines = createInterface({ input: process.stdin, crlfDelay: Infinity });
  lines.on("line", (line) => {
    if (!line.trim()) return;
    let message;
    try {
      message = JSON.parse(line);
    } catch {
      replyError(null, -32700, "Parse error");
      return;
    }
    if (Array.isArray(message)) message.forEach((item) => void handle(item));
    else void handle(message);
  });
  lines.on("close", () => {
    stdinClosed = true;
    if (inFlight === 0) process.exit(0);
    log(`stdin closed; waiting for ${inFlight} in-flight call(s)`);
  });
}

const cliArgs = process.argv.slice(2);
if (cliArgs.length > 0) await runCli(cliArgs);
else runServer();
