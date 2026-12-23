# ADR-0029: Agent tools through the WordPress Abilities API (checkpoint 6A)

- Status: **Accepted (D83: A, product owner, 2026-12-23, PR #44)**. It applies D77 to D82 and the D81 amendment (F3: B), recorded on PR #43.
- Date: 2026-12-22
- Relates to:
  - ARCHITECTURE.md §15 (security and privacy), §19 (AI readiness).
  - `docs/AI_READINESS.md`, `docs/PHASE_6_PLAN.md` (checkpoint 6A).
  - ADR-0020 (settings), ADR-0027 (retention), ADR-0028 (privacy and reveal).

## Context

Phase 6 makes the core ready for AI agents without adding a model call. WordPress 6.9 added the Abilities API: a plugin registers named tools with input and output schemas and a permission callback, and WordPress offers them to PHP code (`wp_get_ability()->execute()`), to the REST API (`/wp-abilities/v1`) and, through the MCP Adapter plugin, to MCP clients. The plugin still supports WordPress 6.6, and AGENTS.md forbids exposing any write, send, replay, activate or credential tool by default.

Checkpoint 6A adds the first group: read-only discovery and synthetic preview tools.

## Decision

### Availability and switches

- The tools exist only on WordPress with the Abilities API (6.9 and later: `wp_register_ability`, `wp_register_ability_category` and `WP_Ability`). Earlier versions hook nothing, and the plugin works as before. The plugin's floor stays 6.6 (D82).
- One option, `webhook_craft_agent_access`, holds a switch per group. Every switch is off by default. A tool whose switch is off is **not registered** at all (D79), so REST answers `rest_ability_not_found` and MCP `ability_not_found`. 6A ships one switch, `discovery`. The read, draft, log and MCP switches come with their tools in 6B and 6C, since a switch with nothing behind it would be placeholder UI.
- The switches are fields of `PATCH /settings` (`agent_access`, an object of booleans with no other keys) under `webhook_craft_manage_settings`. They are checked before any other change of the request is applied. `GET /settings` returns them with `available`. Saving changes an option only and sends nothing. The option is removed on uninstall.
- Tools use `meta.show_in_rest: true` and never `meta.public` or `meta.mcp.public`, so the MCP Adapter does not list them in 6A. The annotations are `readonly: true`, `destructive: false`, `idempotent: true`, so REST runs them with `GET`.

### The discovery tools

All eight need `webhook_craft_manage_flows` (D80) and the `webhook-craft` category:

| Tool | Answer |
|---|---|
| `list-triggers` | Available triggers, optionally for one provider; unavailable ones with their reason |
| `list-providers` | Providers in scope of a trigger |
| `get-field-schema` | Fields of a trigger, optionally of one provider, with type, nullability and sensitivity |
| `list-transformers` | Transformers, optionally by accepted type or category |
| `get-transformer-schema` | One transformer's options and types |
| `validate-flow` | The publish checks for a flow definition given as JSON text |
| `transform-data` | A transformer chain run on a JSON value the caller supplies |
| `preview-payload` | A flow previewed with one of the plugin's synthetic samples |

- Flow definitions, values and chains are passed as JSON text, so the engine's strict decoder keeps numbers exact and objects apart from lists. Each text is limited to the flow input limit.
- **No network and no writes.** No tool sends a request, queues a delivery, or writes a flow, revision or credential.
- **Synthetic data only.** `preview-payload` takes only a sample ID from the plugin's synthetic samples (`webhook_craft_agent_synthetic_only` otherwise), never an order, post, user or comment ID. A payload that would contain personal fields is withheld (`redacted`, no payload) even from a synthetic sample, so an agent never receives a value shaped like personal data. The request is returned without its URL or body: method, header names, content type, authentication type and timeout.
- `transform-data` builds a one-entry flow around the value and previews it with a synthetic post. Its error pointers are relative to its own input (`/value`, `/transforms/N`). A value text that is not exactly one JSON value is refused before it is used (`webhook_craft_definition_unreadable`).
- Answers contain no URL, email address or credential.

### Permission, quota and audit

- The permission callback returns a boolean and charges nothing (D81). It refuses when the tool's switch is off, nobody is logged in, or the user lacks the capability, and writes one audit row per refusal, without deduplication.
- The execute callback checks permission again, charges the quota once per call, runs the tool, and writes one audit row with the outcome (`ok` or the error code).
- **Quota:** 60 calls per user per calendar minute (UTC), counted in `webhook_craft_agent_quota` with one atomic `INSERT … ON DUPLICATE KEY UPDATE calls = LAST_INSERT_ID(calls + 1)`. Separate connections never lose a call, and the object cache plays no part. A counter that cannot be written refuses the call (`webhook_craft_agent_quota_unavailable`, 503): it fails closed. The 61st call is `webhook_craft_agent_rate_limited` (429).
- **Audit:** `webhook_craft_agent_audit` holds user ID, tool name, outcome, an optional target ID and the time. It never holds input or output. A call whose audit row cannot be written returns `webhook_craft_agent_audit_failed` (503) instead of its result.
- Input that breaks the tool's schema is refused by WordPress before any plugin code runs, so it is not audited and uses no quota (D81 amendment, F3: B).
- Retention: the watchdog deletes audit rows older than the retention setting and quota rows older than ten minutes, in batches. A failure is recorded in the dispatch health (`webhook_craft_agent_purge_failed`).
- `GET /health` and the Status screen show whether the tools are available and the calls of the last 24 hours, with how many were refused or failed. It takes one query.
- Schema version 6 adds both tables.

### Errors by channel

| Refusal | Direct `execute()` | REST | MCP (6C) |
|---|---|---|---|
| Switched off | not registered | `rest_ability_not_found` | `ability_not_found` |
| Invalid input | `ability_invalid_input` | `ability_invalid_input` (400) | tool error |
| Permission | `ability_invalid_permissions` | `rest_ability_cannot_execute` | tool error |
| Rate limit | `webhook_craft_agent_rate_limited` | same (429) | tool error |
| Engine refusal | the engine's code | same | tool error |

### Tests

Ability tests carry the `abilities` group and run on WordPress 6.9 (a new integration job) and on the latest version. The `abilities-absent` group checks the 6.6 job: nothing is hooked and the settings say the tools are unavailable. Each job excludes the other group, so no test is skipped.

## Consequences

- An administrator can let an agent explore the plugin without letting it read site data or send anything.
- Agents see no tools on WordPress before 6.9. The Status screen says so.
- Every call costs two writes (quota and audit), bounded by the quota.
- The quota is per user, so several agents signed in as one user share it.

## Not in 6A

Read tools for flows and deliveries, draft tools and log tools (6B); the MCP switch and the MCP Adapter test job (6C); any model call (Phase 7).
