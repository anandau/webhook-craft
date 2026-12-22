# Phase 6 plan: agent-ready core beta

Issue: #7. Phases 2–8 were authorized by the product owner on 2026-12-17 (`.ai/policy.md`). Phase 5 was completed on 2026-12-22 (PR #42). This plan splits Phase 6 into three reviewed checkpoints. Each checkpoint is a separate pull request, and work stops at the end of each one for review. Phase 6 ends the core beta (Phases 0–6).

Normative sources:
- `ARCHITECTURE.md`:
  - §21 (AI-ready architecture): §21.1, the catalog contract; §21.2, the service boundary;
  - §12 (security, privacy and operational safety);
  - §18 (the Phase 6 gate).
- `docs/AI_READINESS.md`: the proposed abilities, their gates, exposure and tests.
- `docs/ROADMAP.md`: the Phase 6 gate.
- `docs/PRODUCT_SPEC.md`: an authorized agent can discover schemas and validate a draft with synthetic data, without gaining live delivery permissions.
- Earlier decisions:
  - D09 and ADR-0005: AI is optional, permission-controlled and off by default.
  - D47: dates are in the site timezone.
  - D67: the retention period.

The same rules apply as in earlier phases:
- No real endpoint, store, customer data, model provider or external agent session.
- Nothing is sent from an ability. No ability publishes, enables, sends, replays, reads or changes a credential, changes a live destination, exports personal data or deletes.

## Platform facts this plan relies on

These were checked on 2026-12-22 against the official pages listed in §21.3. Each checkpoint pins and tests them again.
- **The Abilities API is in WordPress core from 6.9:**
  - Abilities register with `wp_register_ability()` on `wp_abilities_api_init`.
  - Categories register on `wp_abilities_api_categories_init`.
  - Each ability has a JSON Schema for its input and output, an `execute_callback` and a `permission_callback`.
  - Input is validated before the permission check runs, and output is validated after the callback.
- **REST:** an ability is listed and runnable under `wp-abilities/v1` only with `meta.show_in_rest` set to true; the default is false.
  - `meta.public` (WordPress 7.1) turns on every channel at once.
  - Exposure flags never grant permission.
- **How core reports refusals:** on every version from 6.9 to 7.2, checked in `class-wp-ability.php`:
  - Input that fails the ability's input schema is refused by core with `ability_invalid_input`, before the plugin's permission callback runs.
  - Any refusal by the permission callback reaches the caller as core's `ability_invalid_permissions`. Core deliberately hides the plugin's own reason, and a `WP_Error` from the callback also raises a `_doing_it_wrong` notice.
  - From 7.1, the `wp_ability_invoked` action fires for every call, before any check. On 6.9 and 7.0 no plugin code runs for a call that core refuses for invalid input.
- **The MCP Adapter** is a separate plugin in the WordPress.org directory (0.7.4, 2026-12-16; needs WordPress 6.9).
  - Its default server exposes an ability only when `meta.mcp.public` (or `meta.public`) is true.
  - Its execute tool calls the ability's own permission callback.
  - Clients sign in as a WordPress user, usually with an application password.
  - Bundling the adapter as a library is deprecated.
- **The plugin's floor stays WordPress 6.6.** On 6.6 to 6.8 the abilities are absent, the settings say why, and everything else works as before.

## What already exists

The abilities call these services, so no new engine is written (§21):
- **The catalog:** `EngineCatalog` and `FieldCatalog`, also used by `GET /catalog`.
- **Validation:** `FlowLifecycle::issues()`.
- **Synthetic previews:** `PreviewFlow` and `FixtureProvider`.
- **Drafts:** `FlowLifecycle::save_draft()`, which checks the lock version.
- **Delivery history:** `DeliveryHistory` and `DeliverySummary`, for the delivery history screen.
- **Capabilities:** the existing capabilities are reused. Phase 6 adds none.

## What Phase 6 does not do

- **The embedded assistant and model calls:** Phase 7.
- **Importing an API specification:** later.
- **Runtime AI:** later.
- **An AI provider setting:** none is added.
- **Testing a real MCP client:** an external agent session or real model provider is not used.
  - The CI tests call the adapter's endpoint on the local test site only.
  - A real client test would need separate authorization in a controlled staging site.
- **A required dependency on the MCP Adapter:** the plugin header gets no `Requires Plugins` line.
- **Bundling the MCP Adapter:** the plugin does not ship it.

## Product-owner decisions for Phase 6

Decided 2026-12-22 on PR #43: A for D77–D82, with review findings F1 and F2 corrected in this plan. The option text below is what was decided.

| ID | Decision | Choice |
|---|---|---|
| D77 | Checkpoints | **A:** the three checkpoints 6A–6C below |
| D78 | Draft and log tools | **A:** include them in Phase 6 (6B). Each group has its own switch, off by default. Phase 7's assistant then reuses the same draft service |
| D79 | Exposure | **A:** a new *Agent access* card in Settings, all off by default, with four switches:<br>1. discovery and synthetic tools;<br>2. read flows;<br>3. write drafts;<br>4. delivery logs.<br>A fifth switch, *Also offer to MCP clients*, sets `meta.mcp.public` on the abilities of groups 1, 2 and 4 only. Draft writing stays REST-only. Abilities whose switch is off are not registered at all. Those that are on use `meta.show_in_rest`, never `meta.public` |
| D80 | Permissions | **A:** the existing capabilities: `manage_flows` for groups 1–3, `view_logs` for group 4. Each call is checked again inside the ability: the user, the switch and the object. A draft write can never touch the destination, credentials, the published revision or the enabled state |
| D81 | Audit and limits | **A, with F1 and F2:** an audit table (schema v6). A row holds the user ID, ability ID, time, outcome code and target ID, and never the input or output. It is purged by the retention setting (D67), and a health line shows the count for the last 24 hours.<br>**What is audited (F2):** every call that reaches the plugin's permission callback, allowed or refused, on every version. A call that core refuses for invalid input runs no plugin code and does no work; it is audited from 7.1 (through `wp_ability_invoked`) and not on 6.9 or 7.0, which is documented.<br>**Limits (F1):**<br>• 60 calls per user per calendar minute, counted in a database table by one atomic statement, so concurrent calls cannot both pass and an emptied cache cannot reset the count;<br>• if the counter cannot be written, the call is refused (fails closed);<br>• inputs bounded by the engine's existing size and depth limits |
| D82 | Versions and CI | **A, with F2:** the abilities need WordPress 6.9 or later. The plugin floor stays 6.6.<br>• The integration jobs run the ability tests on WordPress latest and check, on 6.6, that the abilities are absent and nothing breaks.<br>• 6A adds an integration job pinned to WordPress 6.9, the ability floor, which runs the ability tests there too.<br>• 6C adds one CI job that installs the MCP Adapter 0.7.4 from WordPress.org on the local test site, test-only and never shipped, and calls the abilities through its endpoint |

## Checkpoints

| Checkpoint | Scope | Out of scope |
|---|---|---|
| **6A** Abilities adapter: discovery, validation, transform and synthetic preview | **Adapter:**<br>• feature-detected with `function_exists( 'wp_register_ability' )`;<br>• the `webhook-craft` category;<br>• every ability calls the shared services.<br>**Group 1 abilities:** `list-triggers`, `list-providers`, `get-field-schema`, `list-transformers`, `get-transformer-schema`, `validate-flow`, `transform-data` and `preview-payload` (synthetic fixtures only). Each has input and output schemas and the annotations `readonly: true` and `destructive: false`.<br>**Infrastructure:**<br>• the *Agent access* settings card, with all switches and the 6.9 note;<br>• the audit table and limits (D81);<br>• the ADR | Read, draft and log abilities; MCP |
| **6B** Read, draft and log tools (D78) | **Group 2:**<br>• `list-flows` and `get-flow`: safe projections with no URL, credential or sensitive literal.<br>**Group 3:**<br>• `create-draft-flow`, which creates a disabled flow with no destination and no credential;<br>• `update-draft-flow`, which takes the lock version and an allowed patch, and touches the draft only.<br>**Group 4:**<br>• `get-delivery-logs`, which returns summaries and error codes, with no bodies or URLs;<br>• `diagnose-delivery`, which returns redacted, deterministic context. | Publish, enable, test send, replay; any model call |
| **6C** MCP opt-in and the beta review | **MCP:**<br>• `meta.mcp.public` on the chosen groups (D79);<br>• the MCP CI job (D82).<br>**Hostile-input tests:** through REST and MCP.<br>**Docs:**<br>• `docs/AGENT_ACCESS.md`: setup, application passwords, revoking access and what each tool can and cannot do;<br>• `readme.txt` and the compatibility matrix updated.<br>**The core beta review checklist** | A real MCP client or model |

## 6A acceptance criteria

1. **Absent API:** on WordPress 6.6 nothing is registered and nothing fails. The settings card says the feature needs WordPress 6.9. All existing tests pass.
2. **Default exposure:** on WordPress latest with the default settings, no `webhook-craft/*` ability is registered. A test lists the registry to check.
3. **Group 1 on:** the eight abilities are registered with input and output schemas and the right annotations. None has `meta.public` or `meta.mcp.public`.
4. **Permissions:**
   - A user without `manage_flows`, a logged-out request, and a call after the switch is turned off are each refused.
   - Calls made directly through `WP_Ability::execute()` are refused too, not only REST calls.
   - The capability combinations are tested.
   - **Error codes (F2):** on WordPress 6.9 and latest alike, the caller sees core's `ability_invalid_permissions`, and the audit row records the plugin's own reason, such as `webhook_craft_agent_disabled` or `webhook_craft_agent_rate_limited`. The permission callback returns `false`, never a `WP_Error`, so core raises no notice.
5. **No network, no send:**
   - A test fails if any ability call reaches the HTTP layer, queues a delivery, or writes a flow.
   - `preview-payload` refuses a real-record sample with a stable code.
6. **No secrets or personal data:** outputs are checked for:
   - URLs;
   - emails;
   - credential values;
   - the synthetic personal values from fixtures, which must be redacted as in the admin preview.
7. **Bad input:** each case is refused before any work runs:
   - input that breaks the ability's input schema: wrong types, missing required values, unknown properties. Core refuses it with `ability_invalid_input` on 6.9 and latest.
   - input that passes the schema but not the engine: unknown trigger, field or transformer IDs, too deep or too large input. The plugin refuses it with its existing stable codes.
8. **Audit (F2):**
   - Each call that reaches the permission callback writes one audit row with no input or output: allowed calls, refused calls and rate-limited calls.
   - On WordPress 7.1 and later, a call refused by core for invalid input is audited too. On 6.9, a test shows that such a call writes nothing and runs no plugin code.
9. **The rate limit (F1):**
   - The 61st call by one user within a calendar minute is refused; the next minute allows calls again.
   - Concurrent calls are counted exactly: a test makes several calls through separate database connections and none is lost.
   - Emptying the object cache mid-minute does not reset the count.
   - If the counter's table cannot be written, the call is refused.
10. **Unchanged behavior:** the admin UI, REST and delivery behave the same with the feature on or off.
11. **CI:** all jobs are green on the final head, including the new WordPress 6.9 integration job.

## 6B acceptance criteria

1. **Read tools:**
   - `list-flows` and `get-flow` return no destination URL, credential ID or value, or sensitive literal; a test checks every field.
   - Unknown or other-site IDs are refused.
2. **Draft tools:**
   - `create-draft-flow` creates a disabled flow with no destination or credential. It can never publish or enable it.
   - `update-draft-flow`:
     - refuses a stale lock version;
     - refuses a patch that touches the destination, credentials, published revision or enabled state;
     - never changes what is delivered.
   - Tests check that a live flow keeps sending its published revision after a draft update.
3. **Log tools:**
   - They need `view_logs` and the logs switch.
   - They return status, times, attempt counts, HTTP codes and error codes only: no request or response body, URL, header or personal data.
   - Erased deliveries (5B) show nothing more than the history screen does.
4. **Exposure:** the switches are independent; each group is absent unless its own switch is on.
5. **Audit and limits:** as in 6A, with the target ID recorded.
6. **CI:** all jobs are green on the final head.

## 6C acceptance criteria

1. **Default MCP exposure:** with the MCP switch off, the adapter's discover tool lists no `webhook-craft` ability.
2. **MCP on:**
   - Only groups 1, 2 and 4 are listed.
   - Draft writing is never offered to MCP.
   - Running an ability through the adapter applies the same checks, audit and limits as REST.
3. **Hostile-input tests, through REST and MCP:**
   - a user without the capability;
   - a user from another role;
   - a request without a nonce;
   - forged IDs;
   - oversized or deep input;
   - instructions hidden in field values or flow names, which change nothing and trigger no action.
4. **Adapter absent:** without the adapter, or with it on WordPress 6.6, the plugin works unchanged.
5. **`docs/AGENT_ACCESS.md`:** it explains setup, application passwords, revoking access, and the list of tools with what each cannot do.
6. **The core beta review:** the checklist covers the §17 and §18 gates for Phases 0–6 and is recorded in `docs/IMPLEMENTATION_STATUS.md`.
7. **CI:** all jobs are green on the final head.

## Proposed technical choices (decided in the checkpoint ADRs)

- **One adapter class:**
  - It registers the category and the abilities on the core hooks, only when the API exists and the group's switch is on.
  - Each ability is a small class that calls one application service.
- **One permission check for every ability:**
  1. the API exists;
  2. the switch is on;
  3. the user is logged in;
  4. the user has the capability;
  5. the rate limit allows the call;
  6. object access, where an object is involved.

  It returns `true` or `false`, so REST, MCP and direct calls get the same answer: core's `ability_invalid_permissions` when refused. The plugin's reason goes into the audit row only.
- **Output DTOs built for agents:** they are separate from the REST responses, so a later REST field can never leak into an ability.
- **The rate limit (F1):** a `{prefix}webhook_craft_agent_quota` table (schema v6) with one row per user and calendar minute. One statement counts the call: `INSERT … ON DUPLICATE KEY UPDATE calls = LAST_INSERT_ID(calls + 1)`, then `LAST_INSERT_ID()` returns this call's number. That is atomic in the database, needs no cache, and survives a cache flush. Rows older than ten minutes are purged by the retention job. A failed write refuses the call.
- **The audit table:** `{prefix}webhook_craft_agent_audit` (schema v6). The permission callback writes the row for refused calls; the execute callback writes it for allowed calls, with the outcome. From 7.1, a `wp_ability_invoked` listener notes each `webhook-craft/*` call, and a call that never reaches the permission callback is recorded as `ability_invalid_input` at the end of the request. It is purged by the retention job.
