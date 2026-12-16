# ADR-0005: AI and agent exposure

- Status: Proposed. Abilities are Phase 6; the AI Client is Phase 7. Nothing is exposed in Phase 0. The Phase 0 review recommends acceptance; awaiting product-owner approval.
- Date: 2026-12-16

## Decision

- AI and MCP are optional. The plugin activates and works fully without the Abilities API, an MCP adapter or the AI Client. Phase 0 only feature-detects `wp_register_ability` and `wp_ai_client_prompt` for the health screen.
- External exposure is **off by default**. When an administrator enables it, only low-risk, read-only, local abilities are offered: list triggers, providers and transformers; get schemas; validate; transform synthetic input; synthetic preview. Draft-write and diagnostics are behind separate opt-ins. Send, replay, publish, enable, credential and endpoint abilities are never registered.
- The registry definitions built in Phase 0 (stable IDs, typed accepted and output types, options schemas, synthetic examples, sensitivity) and the shared AST v1 JSON Schema are the contract that the UI, REST and agents all consume. There is no second configuration format.
- `TransformerInterface` is for deterministic converters only. Model calls must never implement it.

## Open questions

- Exact public metadata flags for Abilities API and MCP adapter registration must be checked against pinned versions in Phase 6.
- The provider, privacy and cost disclosure wording for Phase 7.

## Review recommendation (awaiting product-owner acceptance)

Preserve optional, permission-controlled AI integration: off by default, feature-detected, read-only and synthetic-data abilities first, and no send, replay, credential or activation abilities.
