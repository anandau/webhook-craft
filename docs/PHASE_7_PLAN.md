# Phase 7 plan: AI-assisted launch candidate

Issue: #8. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). Phase 6 was completed on 2026-12-24 (PR #47), which finished the core beta (Phases 0–6). This plan splits Phase 7 into three reviewed checkpoints. Each checkpoint is a separate pull request, and work stops at the end of each one for review.

Normative sources:
- `ARCHITECTURE.md`:
  - §21 (AI-ready architecture): §21.2, the service boundary and the draft proposal;
  - §12 (security, privacy and operational safety);
  - §18 (the Phase 7 gate: native AI Client adapter, prompt-to-draft, field transformer proposals, configuration diff and explicit approval; fake model tests, schema validation, privacy and consent controls, works without AI, provider compatibility tested).
- `docs/AI_READINESS.md`: the proposal format, what may be sent to a model, and the tests.
- `docs/UI_UX.md`, "AI interactions (Phase 7)": Create with AI and field-level Ask AI.
- `docs/PRODUCT_SPEC.md`: the manual experience remains complete.
- `docs/ROADMAP.md`: the Phase 7 gate and the launch decision.
- Earlier decisions:
  - D09 and ADR-0005: AI is optional, permission-controlled and off by default.
  - D65: no live-site pilot.
  - D85: agents see typed payload text, with URLs and emails withheld.

The same rules apply as in earlier phases:
- No real endpoint, store, customer data or model provider in tests or during development. Every model call in tests goes to a fake provider.
- A model never publishes, enables, sends, replays, reads or changes a credential, or sets a live destination. Its output is a proposal; only an administrator's explicit Apply writes it, and only to a draft.

## Platform facts this plan relies on

Checked on 2026-12-25 against the WordPress 7.0 and 7.2 core source (`wp-includes/ai-client.php` and `wp-includes/ai-client/`). Each checkpoint pins and tests them again.
- **The AI Client is in WordPress core from 7.0.** The current release is 7.2.
  - `wp_ai_client_prompt( $prompt )` returns a `WP_AI_Client_Prompt_Builder`.
  - The builder has `using_system_instruction()`, `using_max_tokens()`, `using_temperature()`, `as_json_response( $schema )`, `is_supported_for_text_generation()` and `generate_text()`.
  - Generating methods return a `WP_Error` instead of throwing.
- **Site-wide controls:**
  - `wp_supports_ai()` is false when the `WP_AI_SUPPORT` constant is false or the `wp_supports_ai` filter returns false.
  - The `wp_ai_client_prevent_prompt` filter can block any prompt.
  - The `wp_ai_client_default_request_timeout` filter sets the request timeout.
- **Providers and keys:** an administrator sets up a provider under core's Settings › Connectors. The plugin stores no provider key and never asks for one.
- **The plugin's floor stays WordPress 6.6.** On 6.6 to 6.9, the AI features are absent, the settings say why, and everything else works as before.

## What already exists

The assistant calls these services, so no new engine is written (§21):
- **The catalog:** `EngineCatalog` and `FieldCatalog`.
- **Validation:** `FlowLifecycle::issues()`.
- **Synthetic previews:** `PreviewFlow` and `FixtureProvider`.
- **Drafts:** `FlowLifecycle::save_draft()`, which checks the lock version.
- **Safe projections:** the definition view from 6B, which withholds the destination, credentials, URLs and emails (D85).
- **Quota and audit tables:** from 6A.

## What Phase 7 does not do

- Importing an API specification, diagnosing failed deliveries with AI, and runtime AI: Phase 8 or later.
- A provider setting or key store in the plugin.
- Storing prompts or replies.
- Any model call during normal delivery, preview, validation, autosave or retry.
- Agent abilities that call a model.

## Product-owner decisions for Phase 7

All five were decided on 2026-12-25 with the recommended option (decision log row D19). The checkpoint ADRs record the design that applies them, starting with ADR-0032 for 7A.

- **D93 (A):** accept this plan, including a CI job pinned to WordPress 7.0 (the AI feature floor) next to the existing 6.6, 6.9 and latest jobs.
- **D94 (A):** the AI assistant needs WordPress 7.0 or later and a provider set up in Settings › Connectors. It is off by default, behind a switch in Settings, and only administrators can use it.
- **D95 (A):** what is sent to the provider (see "What a request contains").
- **D96 (A):** usage limits, and what is kept after a request.
- **D97 (A):** a real provider is tried once before the launch candidate is called done: by the product owner, on the local test site, with synthetic data and their own key in Settings › Connectors.

## Checkpoints

| Checkpoint | Delivers |
|---|---|
| **7A: proposal service** | AI Client adapter, availability check, settings switch, proposal schema, server-side validation, diff, REST `propose` route; fake provider tests. No admin UI beyond the switch. |
| **7B: admin assistant** | Create with AI on the Flows list, Ask AI on a payload field, the review screen (assumptions, unresolved items, validation, synthetic preview, diff), explicit Apply to draft. |
| **7C: hardening and launch candidate review** | Prompt-injection and hostile-output tests, privacy and readme disclosure, docs, the launch decision checklist, and the D97 provider check if chosen. |

## 7A acceptance criteria

- **Availability:** `AiAvailability` reports exactly one state: `unsupported_wordpress`, `disabled_by_site`, `no_provider`, `switched_off` or `ready`. The settings screen shows each state in plain words. No other screen changes.
- **The adapter** is the only class that calls `wp_ai_client_prompt()`. It sets a system instruction, a JSON output schema, a token limit and a timeout. A `ModelGateway` interface lets tests swap in a fake.
- **Proposals:** `ProposeFlow` takes the request text, the target (`new_flow`, `existing_draft` with its lock version, or `field_chain` with a field path) and returns `{schema_version, base_lock_version, candidate, assumptions, unresolved, warnings, issues, diff}`.
  - The model output is parsed as strict JSON and checked against the proposal schema, then validated by `FlowLifecycle::issues()` exactly like manual input.
  - A destination is never accepted from the model. It always comes back as an unresolved item ("Enter the destination URL").
  - Credentials, headers, query values and any URL or email in the output are refused and listed as warnings.
  - Malformed output gets at most one corrective retry; then it is an ordinary error.
- **REST:** `POST /webhook-craft/v1/ai/proposals` requires the administrator capability, the switch on and a nonce. It never writes a flow.
- **Errors:** provider unavailable, timeout, blocked by the site, quota reached and malformed output each give their own code and message.
- **Tests:** fake provider only. No model call from event capture, delivery, preview, validation, autosave, retry or any ability. Every malformed shape the schema allows a fake to return is covered.

## 7B acceptance criteria

- **Create with AI** appears on the Flows list and the empty state only when the assistant is ready. Otherwise it is absent, and Create manually is unchanged.
- **Ask AI** on a payload field proposes a transformer chain for that field. The review shows the chain, the input and output types, and a synthetic preview.
- **The review** shows the provider name, the disclosure (what is sent, that the provider may charge), assumptions, unresolved items, validation issues, a synthetic preview and a diff against the current draft.
- **Apply** writes only a draft, with the lock version from the proposal. A changed draft refuses the apply and asks to propose again. Publish, enable, test send, destinations and credentials stay manual.
- **Failure never blocks manual editing.** Errors appear in the panel and the editor stays usable.
- **Browser tests** with a fake provider cover create, field chain, stale lock, error and unavailable states. Accessibility checks pass.

## 7C acceptance criteria

- **Hostile input:** request text, flow names, typed payload text and catalog descriptions that try to give instructions cannot cause a write, a send, a destination, a credential read or a call to any tool. The model gets no tools (`using_abilities` and function declarations are never set).
- **Hostile output:** oversized, deeply nested, wrong-typed, unknown-ID, executable-looking and URL-bearing output is refused safely.
- **Docs:** `PRIVACY.md`, `readme.txt` (AI disclosure), an assistant guide and `docs/IMPLEMENTATION_STATUS.md`.
- **Launch candidate review** against `docs/ROADMAP.md` "Launch decision": what is met, what is open, and what needs the product owner (clearance, submission).
- **D97**, if chosen.

## What a request contains (D95)

Sent to the provider configured in Connectors, only when the administrator presses the button:
- the request text the administrator typed;
- the catalog subset the target needs: trigger, field, transformer and condition IDs with their types and synthetic examples;
- for an existing draft: its definition through the 6B safe projection. The destination, headers, query, credentials and any URL or email are withheld. Other typed text is sent, as with agents (D85).

Never sent: real records, delivery contents or responses, credentials, destination URLs, site URL, user names or emails.

## Proposed technical choices (decided in the checkpoint ADRs)

- **ADR-0032 (7A):** the AI Client adapter, availability states, proposal schema, the no-destination rule, and the error table.
- **Limits (D96):** 10 proposals per administrator per hour, counted in the AI request log (ADR-0032 §6; the 6A quota table keeps per-minute rows for only 10 minutes); at most 1 corrective retry; a 60-second timeout; at most 4,000 output tokens.
- **Kept after a request (D96):** one row in the AI request log with user, time, target, outcome, provider and model IDs and token counts. No prompt or reply text.
- **Versions:** the AI feature runs on WordPress 7.0 and later; CI tests 7.0 (pinned) and latest with a fake provider, and 6.6 and 6.9 with the feature absent.
