# AI readiness: contracts, trust and execution

## Architecture
React, REST, Abilities API and optional embedded AI call shared application services. Registry definitions and versioned AST are authoritative. AI is a planner, deterministic PHP is executor. No code generation/execution, no agent-triggered real delivery in beta, no separate AI configuration format. Normal flows are local, except for configured HTTP destination; optional AI transmits selected information to administrator-configured provider only on request. Feature-detect APIs and provider readiness; no required AI provider, separate chat service or plugin-specific API key store. Use native WordPress AI Client where supported; no direct dependency on one model. Verify exact APIs and adapter compatibility against installed versions. WordPress Abilities API registration uses core lifecycle and permission callbacks; MCP exposure is a separate explicit opt-in with compatible adapter and authenticated connection, not a promise of universal client compatibility.

## Catalog contract
All capabilities have stable IDs, machine description, translated label, version, availability, side effects, JSON schema, typed inputs/outputs, constraints, examples (synthetic), sensitivity, permissions. UI hints separate from validation. For transform options, respect canonical names (`phone.normalize` region/format E164) and scopes in architecture. Do not expose full database schema, unrestricted metadata or secrets. Use structural JSON Schema and server semantic validation, bound recursion/size/ops. Stable error structure `{code,path,message,details_safe}`; trace `{node_path,transform_index,input_type,output_type,input_redacted,output_redacted,error}`. Redaction is server-side. Missing/null/false/zero distinct. Model output must not invent field IDs; unsupported operations become questions or suggestions, never auto-installed code.

## Proposed abilities (namespace webhook-craft)
| ID suffix | Input → output | Required gate / exposure |
|---|---|---|
| list-triggers | filter → available trigger definitions | manage_flows; opt-in read |
| list-providers | trigger → allowed provider definitions | manage_flows; opt-in read |
| get-field-schema | trigger/provider/scope → field definitions | manage_flows; exclude inaccessible fields |
| list-transformers | type/category → definitions | manage_flows; opt-in read |
| get-transformer-schema | id → options and examples | manage_flows |
| validate-flow | definition → errors/warnings | manage_flows; no writes or network |
| transform-data | typed synthetic input + chain → output/trace | manage_flows; bounded local compute; no data fetch |
| preview-payload | definition + fixture ID → redacted preview | manage_flows; synthetic only for beta agent path |
| list-flows | filters/page → safe summaries | separate explicit read config opt-in; no secrets/URLs |
| get-flow | id → safe definition projection | same + object access; redact destination and sensitive literals |
| create-draft-flow | candidate + explicit user-scoped write permission → draft ID | separate opt-in draft write; disabled, no destination credential |
| update-draft-flow | id + lock version + allowed patch → draft | draft-only; no active revision or endpoint modification; separate opt-in |
| get-delivery-logs | filters/page → safe summary/error code | restricted opt-in + view_logs; no raw bodies/URLs |
| diagnose-delivery | id → redacted deterministic diagnostic context | restricted opt-in + view_logs; no model call by default |

Default external exposure off. When enabled, allow only selected low-risk discovery, validation, local transform and synthetic preview capabilities. Draft write and diagnostics require separate administrator controls. Use explicit capability and object/site authorization on every execution, including internal calls; MCP metadata is not access control. Never register external abilities for credential reads, publishing, enabling, changing live destinations, sending, replay, exporting PII or deleting. Verify correct core and adapter public metadata flags with pinned version; fail closed. Log safe actor ID, ability ID, time, outcome and target ID; never input/output bodies. Enforce quotas, bounded work and no cross-site access; revoke access via connection/user permissions and plugin setting.

## Embedded assistant: Phase 7
Input: user intent, sanitized catalog subset, synthetic examples, optional safe draft projection. Output: structured proposal `{schema_version,base_lock_version, candidate_definition_or_patch, assumptions, unresolved, warnings}`. Never accept an executable expression, secret or URL as trusted. Validate server-side, show diff, allow user edit, explicit Apply writes only draft. Publish/enable/test are separate human actions using normal authorization. No automatic retries to model beyond small configured limit. AI requests explicitly invoked and rate limited; model timeout/cancel, provider unavailable and malformed responses handled as ordinary errors. Model instructions or imported documents cannot grant permissions. No model output controls transport or tools beyond allowed proposal types. Do not pass broad execution abilities to model. Synthetic samples default; no raw customer data, auth headers, URLs containing tokens, credentials or delivery response content in prompts. If future real data diagnosis is introduced, require granular redaction, capability and consent with clear external processing notice and documented retention. Do not store prompt/completion history by default.

## Later API import and diagnosis
Start with pasted JSON/OpenAPI or uploaded bounded spec; parse as data, no execution. Do not auto-fetch referenced URLs or remote `$ref`. Limit parser size/depth; reject unsupported constructs and external references. URL import requires separate SSRF policy, explicit user consent, no credentials and no private networks. Map required fields, types, enum constraints, nested arrays and auth requirements; never assume destination schema is valid or generate live calls. AI diagnosis from redacted structured errors proposes a diff, never modifies active flow or replays. Treat API docs, error messages and samples as untrusted prompt-injection sources.

## Runtime AI later
Non-deterministic, side-effecting model requests must NOT masquerade as pure TransformerInterface implementations. Separate async preparation contract with consent, provider/model provenance, schema validation, token/size/budget limits, timeouts, policy, persisted chosen output for retries and defined failure behavior. No inference on event hook; no repeated inference on delivery retries. Defer until separately designed and tested.

## Tests
Fake provider and transport only. Assert no AI invocation for normal event, preview or retry; no network for discovery/validate/transform/synthetic preview; unauthorized abilities rejected and absent from default exposure; redacted DTOs contain no URL/token/PII; output schemas checked; prompt injection cannot trigger actions; invalid IDs/types/depth/missing values rejected; stale revision prevents patch; drafts never enabled; unconfigured provider/manual-only WP still works; adapter absent gracefully. Verify real model/provider and MCP client in controlled staging only with explicit authorization and no customer data.
