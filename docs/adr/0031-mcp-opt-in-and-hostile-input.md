# ADR-0031: MCP opt-in, hostile-input tests and the core beta review (checkpoint 6C)

- Status: **Accepted (D91: A, product owner, 2026-12-24, PR #47)**. It applies D79 (the fifth switch) and D82 (the MCP job) of the Phase 6 plan (PR #43), and builds on ADR-0029 and ADR-0030.
- Date: 2026-12-24
- Relates to:
  - ARCHITECTURE.md §12 (security and privacy), §17 (tests), §18 (Phase 6 gate), §21 (AI readiness).
  - `docs/AI_READINESS.md`, `docs/PHASE_6_PLAN.md` (checkpoint 6C), `docs/AGENT_ACCESS.md`.
  - ADR-0029 (agent tools), ADR-0030 (read, draft and log tools).

## Context

6A and 6B registered the agent tools for the WordPress Abilities API and the REST channel only. The MCP Adapter is a separate plugin (0.7.4 on WordPress.org, WordPress 6.9+) that offers abilities to MCP clients, such as desktop AI apps. Its default server exposes an ability when `meta.mcp.public` is true, or, when that key is absent, when `meta.public` is true. It reaches an ability through its own `execute-ability` tool, which checks the user, the exposure and the ability's own permission before calling `WP_Ability::execute()`, which checks again. It returns refusals to the client as a tool error that carries only the error message.

D79 asked for a fifth switch, *Also offer to MCP clients*, for the discovery, read and log groups, never for draft writing. D82 asked for a CI job that installs the adapter for the tests only.

## Decision

### The switch

- `mcp` joins the switches in `webhook_craft_agent_access`. It is off by default and independent: it turns no tool group on, and no group turns it on. Saved alone, it registers nothing.
- The REST settings route accepts it like the other switches, and the Agent access card shows it last, with its help: the drafts are never offered, and every call keeps the same checks, limit and activity log.

### What MCP sees

- Every tool states `meta.mcp.public` **explicitly**:
  - `true` only while the MCP switch and the tool's group are on, and the group is `discovery`, `read` or `logs`;
  - `false` otherwise, including always for `create-draft-flow` and `update-draft-flow`.
- The explicit value is read by the adapter before `meta.public`, so another plugin that sets `meta.public` on every ability cannot offer the draft tools, or any tool while the switch is off, to MCP. `meta.public` itself is still never set.
- A tool whose group is off is still not registered at all, so it does not exist for REST or MCP.
- The adapter has no separate audit or limit: every MCP call goes through the same permission callback and execute callback as REST, so it gets the same checks, the 60-per-minute quota and one audit row per call (ADR-0029). The adapter's repeated permission checks charge no quota.

### Error messages name their code

An MCP client receives only an error's message, not its code. The plugin's agent errors now read *The Webhook Craft agent tool could not complete the request (`<code>`).*, so an MCP client sees the same stable code a REST client gets. The message still holds no input. The MCP column of the error table in the Phase 6 plan becomes:

| Refusal | MCP Adapter `execute-ability` |
|---|---|
| Group switched off, MCP switch off, or a draft tool | the adapter's *not found* tool error; no plugin code runs, nothing is audited |
| Invalid input for the schema | the adapter's tool error with core's message; nothing is audited |
| Permission refused | the adapter's tool error; one audit row with the plugin's reason |
| Rate limit, engine refusal | a tool error whose message names the plugin's code; one audit row |

### Tests

- **`abilities` group (WordPress 6.9 and latest, no adapter):**
  - `AgentMcpSwitchTest`: the switch alone registers nothing; `meta.mcp.public` per group with the switch off and on; drafts always `false`; the settings route saves it alone.
  - `AgentHostileInputTest`, directly and through the REST route: users without the capability in four roles; a cookie request without a nonce (runs as nobody, refused with 401) and with a forged nonce (`rest_cookie_invalid_nonce`); forged IDs (stable not-found codes, the requested ID audited); IDs that are not positive whole numbers, nested objects and unknown keys (refused before plugin code, not audited); input deeper than the engine allows and longer than the schema allows; instructions written into flow names and typed values, which come back as data, or withheld when they hold a URL or email, and change nothing: no flow, draft, revision, delivery, attempt or credential changes, and no HTTP request.
- **MCP suite (`tests/Integration/Mcp`, `phpunit.mcp.xml.dist`):** an MCP client's session over the adapter's REST endpoint, inside the test site (no network): `initialize`, `tools/list`, `discover-abilities` and `execute-ability`. It covers:
  - no Webhook Craft tool offered or run with the switch off;
  - exactly the 12 discovery, read and log tools offered with it on, never the draft tools;
  - a group switched off gone from MCP too;
  - 60 calls succeed and the 61st is refused, with exactly 61 audit rows and 61 quota charges;
  - refusals as tool errors, audited once, never charged;
  - the hostile cases through MCP.
  The bootstrap refuses to run unless the adapter is active.
- **CI job `MCP Adapter on WP …` (D82):** a disposable site (`.wp-env.mcp.json`, port 8900) with the adapter 0.7.4 from WordPress.org, on WordPress 6.9 / PHP 8.1 and latest / PHP 8.3, runs the MCP suite. A third cell installs the adapter on WordPress 6.6, where WordPress refuses to activate it, and runs the integration suite without the tools' group, so the plugin is shown to work unchanged. The adapter is never shipped (`.distignore`) or required (no `Requires Plugins`).

### Documentation

`docs/AGENT_ACCESS.md` explains setup, application passwords (which need HTTPS), revoking access, the MCP switch and each tool with what it cannot do. `readme.txt` and `docs/COMPATIBILITY.md` gain the agent tools and the MCP Adapter. The core beta review checklist is recorded in `docs/IMPLEMENTATION_STATUS.md`.

## Consequences

- A site owner who never touches the MCP switch offers nothing to MCP, even with the adapter installed and every group on for REST.
- With it on, an MCP client can discover and read and diagnose, but never write a draft, publish, enable, send, replay or read a credential.
- The adapter's own error log records refused MCP calls with the plugin's code; it holds no input of the plugin's.

## Not in this decision

- A real MCP client or model (Phase 7 decides model calls).
- Draft writing over MCP, or any write tool over MCP.
- Bundling or requiring the MCP Adapter.
