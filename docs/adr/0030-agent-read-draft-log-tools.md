# ADR-0030: Agent read, draft and log tools (checkpoint 6B)

- Status: **Accepted (D86: A, product owner, 2026-12-23, PR #45)**. It applies D78 to D81 (PR #43), builds on ADR-0029, and records D85: A (product owner, 2026-12-23: typed text is shown, except text that holds a URL or an email address).
- Date: 2026-12-23
- Relates to:
  - ARCHITECTURE.md §12 (security and privacy), §21 (AI readiness).
  - `docs/AI_READINESS.md`, `docs/PHASE_6_PLAN.md` (checkpoint 6B).
  - ADR-0015 (flow lifecycle), ADR-0019 (REST and previews), ADR-0028 (privacy and reveal), ADR-0029 (agent tools).

## Context

Checkpoint 6A added read-only discovery tools that never read a site record. 6B adds the tools of D78: reading flows, writing drafts and reading delivery logs. These touch real flows and deliveries, so each needs a rule for what an agent may see and change. The destination of a flow (URL, headers, query, credential) can hold secrets; delivery requests and responses can hold personal data.

## Decision

### Switches

Three new switches join `discovery` in `webhook_craft_agent_access`: `read`, `drafts` and `logs`. Each is off by default and independent: turning one on turns on nothing else (D79). The settings card shows all four. The MCP switch comes with its job in 6C.

### The tools

| Tool | Group | Capability | Answer |
|---|---|---|---|
| `list-flows` | read | `manage_flows` | One page of flow summaries: name, enabled, has draft, lock version, trigger and revision number of the published revision, times |
| `get-flow` | read | `manage_flows` | One flow's summary, its draft (or else its published definition) as JSON text **without the destination**, a destination summary, and its issues as codes and pointers |
| `create-draft-flow` | drafts | `manage_flows` | A new flow, disabled and unpublished, optionally with a draft that has no destination |
| `update-draft-flow` | drafts | `manage_flows` | The flow's draft replaced, its name changed, or both, with the lock version the agent read |
| `get-delivery-logs` | logs | `view_logs` | One page of delivery summaries: state, test or replay, attempt counts, last HTTP status, last error code, times |
| `diagnose-delivery` | logs | `view_logs` | One delivery's summary, attempts (time, outcome, HTTP status, duration, error code), whether its request is kept, the replay check's code, and findings |

Every tool has the `webhook-craft` category, `meta.show_in_rest: true` and no `meta.public` or `meta.mcp`. The annotations are `readonly: true`, `destructive: false`, `idempotent: true` for the read and log tools, and `readonly: false`, `destructive: false`, `idempotent: false` for the draft tools, which REST therefore runs with `POST`. Each tool declares the target its audit row records: the flow or delivery named in the input, or the flow a draft tool created.

### What an agent sees of a flow (D85: A)

- The `destination` is never included. A summary says whether one is configured, and gives its method, body format, timeout and authentication type, which are not secret.
- The rest of the definition is shown exactly as stored: numbers, money strings, null, `{}` and `[]` keep their exact form. Text typed into it is shown, except text (or an object key) that holds a URL or an email address, which becomes `[withheld]`.
- So a secret typed as plain payload text, instead of stored as a credential, is visible to an agent with the read switch on. The settings text says secrets belong in credentials.
- Summaries show no destination host.

### What a draft tool may write

- A candidate is a definition without a `destination`. One with a destination is refused (`webhook_craft_agent_destination_forbidden`). One holding `[withheld]` anywhere is refused (`webhook_craft_agent_withheld_value`), so a value the agent was not shown is never overwritten with the placeholder.
- `update-draft-flow` keeps the destination of the current draft, or else of the published revision, as it is: the agent never sees or sets where a flow sends.
- Only the draft and the name change. The published revision, the enabled state and the credentials do not, so a live flow keeps sending its published revision until a person publishes. A stale lock version is refused (`webhook_craft_flow_conflict`) and nothing is written.
- `create-draft-flow` creates the flow disabled and unpublished. If its draft cannot be saved, the new flow is removed again.
- Publishing, enabling, test sends and replays stay with people.

### What an agent sees of a delivery

- States, times, attempt counts, HTTP status codes and error codes only. Never the request or response, a URL, a header, an attempt's message or response excerpt, the source record or the data subject.
- A delivery whose request was erased (ADR-0028) shows that it has none, and nothing else.
- **Findings** are stable codes worked out by fixed rules, with no model call:
  - one for the state, such as `webhook_craft_diagnosis_failed` or `webhook_craft_diagnosis_outcome_unknown`;
  - `receiver_rejected` (last answer 4xx), `receiver_error` (5xx) or `no_response` (an error and no HTTP status);
  - `attempts_exhausted`, `test_send`, `replay` and `request_erased`;
  - `flow_disabled` or `credential_unavailable`, from the replay check.

  Every code has the prefix `webhook_craft_diagnosis_`. The same delivery always gives the same findings. The replay check's code is shown for information; no agent tool replays.

### Every answer

As a last check, the runner replaces any string in any tool's answer that holds a URL or an email address with `[withheld]`. Each tool already leaves such values out.

### Errors

Flow and delivery tools return the REST API's stable codes and statuses: `webhook_craft_flow_not_found` (404), `webhook_craft_flow_conflict` (409), `webhook_craft_name_invalid` (400), `webhook_craft_delivery_not_found` (404), `webhook_craft_nothing_to_update` (400), and the refusals above (400). Permission and quota errors are as in ADR-0029.

## Consequences

- An administrator can let an agent read how flows are built, prepare drafts for a person to review and publish, and explain failed deliveries, without letting it see where flows send or any delivery content.
- Secrets typed into payload text are visible to agents with the read switch on; credentials are not.
- An agent cannot edit a draft part it was shown as `[withheld]` without retyping that value.

## Not in 6B

The MCP switch, the MCP Adapter test job and the hostile-input suite through MCP (6C); publishing, enabling, test sends and replays by agents (never by default); any model call (Phase 7).
