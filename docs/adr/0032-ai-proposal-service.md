# ADR-0032: The AI proposal service (checkpoint 7A)

- Status: **Accepted (D101: A, product owner, 2026-12-26, PR #54)**. It applies the Phase 7 plan decisions D93–D97 (product owner, 2026-12-25).
- Date: 2026-12-25
- Relates to:
  - ARCHITECTURE.md §12 (security and privacy), §18 (Phase 7 gate), §21.2 (service boundary and draft proposal).
  - `docs/AI_READINESS.md`, `docs/PHASE_7_PLAN.md` (checkpoint 7A).
  - ADR-0005 (AI optional and off by default), ADR-0029 and ADR-0030 (agent tools, the definition projection and D85).

## Context

WordPress 7.0 added the AI Client to core: `wp_ai_client_prompt()` returns a prompt builder whose generating methods return a `WP_Error` instead of throwing. Administrators set up providers and their keys under Settings › Connectors; a provider is a separate plugin. `wp_supports_ai()` and the `wp_ai_client_prevent_prompt` filter let a site turn AI off or block any prompt.

The plan (D93) splits Phase 7 into 7A (this service), 7B (the admin assistant) and 7C (hardening and the launch candidate review). The product owner decided:

- **D94:** the assistant needs WordPress 7.0+ and a provider from Connectors, is off by default behind a switch in Settings, and only administrators use it.
- **D95:** what is sent: the request text, the catalog subset, and an existing draft through the agent projection (D85). Never records, deliveries, credentials, destination URLs, the site URL or user details.
- **D96:** 10 requests per administrator per hour; one corrective retry; 60-second timeout; 4,000 output tokens; one log row per request without prompt or reply text.
- **D97:** one manual try with a real provider, by the product owner on the local test site with synthetic data, before the launch candidate is called done (7C).

Core's own provider check, `isConfigured()`, can send a request to the provider (some providers check by listing models or generating one token). A settings screen must not do that.

## Decision

### 1. Availability

`AiAvailability::state()` gives exactly one state, checked in this order:

| State | Meaning |
|---|---|
| `unsupported_wordpress` | No AI Client: WordPress before 7.0. |
| `disabled_by_site` | `wp_supports_ai()` is false. |
| `no_provider` | No AI provider connector is set up. |
| `switched_off` | The plugin's switch `webhook_craft_ai_assistant` is off (the default). |
| `ready` | The assistant can be used. |

- **No provider contact.** A provider counts as set up when its connector (from `wp_get_connectors()`) has the type `ai_provider`, the AI Client registry has that provider, and its key is stored as the connector's option, environment variable or constant, or it needs no key. A key that is set but wrong shows up as a provider error when a proposal is asked.
- **The switch** is a new `ai_assistant` boolean in `PATCH /settings`. `GET /settings` returns `ai_assistant: {enabled, state, providers}`, where `providers` lists the IDs and names of the providers set up. Saving the switch never contacts a provider. Uninstall deletes the option.
- **The Settings screen** shows an *AI assistant* card with the disclosure (what is sent, that the provider may charge, the limit, that no text is kept) and the state in plain words. The switch is shown once the state is `switched_off` or `ready`.

### 2. The adapter

- `ModelGateway` is the interface the service uses. `WpAiClientGateway` is the only class that calls `wp_ai_client_prompt()`; tests use a fake.
- Each request sets a system instruction, a JSON reply schema (`as_json_response`), the output token limit and a request timeout (`using_request_options`). It never sets abilities, function declarations or web search, so the model gets no tools.
- Core errors become failure codes: `prompt_prevented` is `blocked`, a network error whose message names a timeout is `timeout`, anything else is `provider_error`. The provider's message is never passed on, because it can repeat prompt text.
- The reply's text, provider ID and name, model ID and token counts are read from the `GenerativeAiResult`. A result without text is `output_invalid`.

### 3. The request and the reply

- **The prompt** is tagged blocks of JSON, each with `<`, `>` and `&` escaped, so typed text cannot close a block:
  - `request`: the request text (1–2,000 characters);
  - `target`: `new_flow`, `existing_draft`, or `field_chain` with the field's pointer;
  - `flow_schema` (definition targets): the flow schema without `destination` and its definitions;
  - `catalog`: triggers, provider fields, transformers and operators with their types and options; a field chain gets the transformers only. No sample values;
  - `current_definition` (existing flows): `DefinitionView::project()`, so no destination, and URL and email text withheld (D85);
  - `field_node` (field chain): the field's node, projected the same way;
  - `correction` (the retry only): a fixed reason; the bad reply is never repeated.
- **The instruction** says the blocks are data, lists the rules (catalog IDs only, never a destination, URL, email, header, query, credential or secret; exact money and null), and asks for one JSON object.
- **The reply** must be exactly `{candidate_json, assumptions, unresolved}`: `candidate_json` is a string holding JSON (a definition object, or a list of transform steps for a field chain), and the notes are lists of strings. A string member works with every provider's structured output, where a free-form object does not.
- **Reading** (`ReplyReader`) uses the strict configuration decoder for the reply and the candidate, with its size, depth, value-count and integer limits. One surrounding Markdown fence is ignored. At most 10 notes of each kind are kept, each cut to 300 characters; a note holding a URL or an email becomes `[withheld]`. Anything else out of format is malformed.
- **One corrective retry** (D96): a malformed reply is asked again once, with the reason. A second malformed reply is `output_invalid`.

### 4. The candidate

`CandidateCleaner` removes what a model may never set, each with a warning `{code, pointer}`:

- `webhook_craft_ai_destination_ignored`: a `destination` member. The current destination, if any, is put back by `DefinitionView::with_destination()`.
- `webhook_craft_ai_address_removed`: text holding a URL or email becomes an empty string; a key holding one is dropped with its member.
- `webhook_craft_ai_withheld_removed`: `[withheld]` text becomes empty, except where the candidate keeps exactly `[withheld]` at a location whose current text was withheld, which gets the current text back. A `[withheld]` key is dropped.

A pointer that would show an address is itself shown as `[withheld]`.

Then the candidate, with the current destination, is validated by `FlowLifecycle::issues()`, exactly like manual input. For a field chain the cleaned steps are placed at `<field>/transforms` of the current definition. `DefinitionDiff` lists `add`, `remove` and `change` operations by JSON Pointer from the current definition (without its destination) to the candidate, at most 200.

### 5. The route

`POST /webhook-craft/v1/ai/proposals` needs `webhook_craft_manage_flows` and `webhook_craft_manage_settings` (administrators by default, D94), a nonce, and the `ready` state. Arguments: `text`, `target`, and `flow_id`, `lock_version` (existing draft and field chain) and `path` (field chain).

- **It never writes a flow.** An existing flow is read at the given lock version; a different version is `webhook_craft_flow_conflict` and a missing flow `webhook_craft_flow_not_found`, both before any model call or count.
- **The answer:** `schema_version` (1), `target`, `flow_id`, `base_lock_version`, `candidate_json` (without destination), `destination_configured`, `assumptions`, `unresolved`, `warnings`, `issues`, `diff` (`null` for a new flow), `field` (`path` and `transforms_json`, field chain only), `provider` (`id`, `name`) and `model`. When no destination is configured, `unresolved` starts with a reminder written by the plugin, not the model, to enter the destination URL (Phase 7 plan, 7A). 7B applies a proposal to the draft with the normal save route and the base lock version.

| Code | Status | When |
|---|---|---|
| `webhook_craft_ai_unavailable` | 503 | The state is not `ready`; `data.state` says which. |
| `webhook_craft_ai_blocked` | 503 | The site blocked the prompt. |
| `webhook_craft_ai_timeout` | 504 | The provider did not answer within 60 seconds. |
| `webhook_craft_ai_provider_error` | 502 | The provider could not be reached or refused. |
| `webhook_craft_ai_quota_reached` | 429 | 10 requests in the last hour. |
| `webhook_craft_ai_output_invalid` | 502 | Malformed after the retry, or a candidate over the configuration limits. |
| `webhook_craft_ai_target_invalid` | 400 | Empty or too long text, an unknown target, or a field pointer that is not a payload node. |

### 6. The request log and the limit

- Schema version 7 adds `webhook_craft_ai_requests`: user, target, flow, outcome, provider, model, prompt and completion tokens, time. Never the request text, the context or the reply.
- **The limit:** `reserve()` writes the row first, then counts the user's rows of the last hour, its own included and refused ones excluded. Over 10, the row is marked `webhook_craft_ai_quota_reached` and no model is called. Two requests at the same moment can both be refused, but never both pass. Tokens of both calls of a retried request are added up.
- Rows older than the retention setting are purged by the agent purge job. Uninstall drops the table with the others.

### 7. What is never done

No model call from event capture, delivery, preview, validation, autosave, retry, the agent tools or the settings screen. No prompt or reply is stored or logged. No URL is fetched. No tool, ability or function declaration is given to a model.

## Tests and CI

- Unit tests: the reply reader (format, fences, every malformed shape, bounded notes, withheld addresses), the cleaner (destination, addresses, `[withheld]` restore, exact types), JSON Pointer and the diff.
- Integration tests with a fake provider: availability on this WordPress, the real adapter's blocked prompt, the settings switch, permissions, a new flow, an existing draft (no destination sent or returned, diff, flow unchanged), a stale lock, a field chain and bad pointers, the corrective retry, provider failures, the hourly limit per administrator, and no HTTP request in any test.
- CI adds an integration job on WordPress 7.0 (the AI feature floor) next to 6.6, 6.9 and latest (D93).

## Consequences

- Sites before WordPress 7.0, or without a provider, see the reason in Settings and everything else works unchanged.
- 7B builds the Create with AI and Ask AI screens on this route without a server change, except Apply, which uses the existing draft save.
- Real-provider behaviour is checked once by the product owner (D97) in 7C.

## Alternatives considered

- **Calling `is_supported_for_text_generation()` or `isConfigured()` for the state:** rejected, because either can contact the provider.
- **The full flow schema as the reply schema:** rejected. Providers' structured output does not all accept recursive schemas, and the server validates the definition anyway.
- **Counting the limit in the agent quota table:** rejected. Its rows are per minute and purged after 10 minutes, and it has no place for the provider and token counts that D96 keeps.
