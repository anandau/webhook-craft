# Architecture decision records

Short records of decisions that refine or clarify `ARCHITECTURE.md`. ADRs do not silently
change the architecture: anything that departs from it is marked **Proposed** and needs
product-owner approval.

**All nine ADRs were accepted on 2026-12-16 as the architectural baseline** at Phase 0 final acceptance (review of PR #10 at `70d7899`). Platform floors stay provisional, and deferred decisions stay deferred, as each ADR records. A later change to an accepted ADR needs a new or superseding ADR.

| ADR | Title | Status | Accepted decision | Deferred or carried forward |
|---|---|---|---|---|
| [0001](0001-platform-compatibility-and-toolchain.md) | Platform compatibility and toolchain | Accepted | PHP 8.1 / WP 6.6 floors (provisional); WooCommerce 9.0 optional floor; Jest retained; no runtime mbstring | Floors confirmed before release; DataViews evaluation in Phase 3 |
| [0002](0002-master-key-provisioning.md) | Master key provisioning | Accepted | External key (constant or environment variable), no fallback | Key rotation in Phase 2; managed-host provisioning before launch |
| [0003](0003-event-capture.md) | Event capture timing | Accepted | Synchronous bounded capture, asynchronous durable delivery; envelope limits | Pilot trigger semantics; p95 measurement (Phase 4) |
| [0004](0004-outbox-and-retry-semantics.md) | Outbox and retry semantics | Accepted | Conservative retry (`safe_only` default, no exactly-once) | Pause behaviour, retention, Action Scheduler bundling (Phase 2) |
| [0005](0005-ai-and-agent-exposure.md) | AI and agent exposure | Accepted | Optional, permission-controlled, off by default | Ability metadata (Phase 6); disclosures (Phase 7) |
| [0006](0006-release-packaging.md) | Release packaging | Accepted | Clean-checkout zip build; no dev files shipped | Release-branch question, LICENSE and readme.txt (Phase 5) |
| [0007](0007-ast-v1-schema-interpretations.md) | AST v1 schema interpretations | Accepted | Publish-only structural schema; `X-Webhook-Craft-Delivery-Id` (applied to ARCHITECTURE.md §10) | Semantic validator (Phase 1); draft validator (Phase 3) |
| [0008](0008-typed-value-representation.md) | Typed value representation | Accepted | String-keyed entry objects; strict RFC3339 | **Phase 1:** duplicate-key policy for imported JSON (prefer rejection) |
| [0009](0009-numeric-precision-contract.md) | Numeric precision contract | Accepted | Decimal strings internally; safe-integer configuration numbers; no floats | **Phase 1:** evaluate explicit, precision-safe decimal-as-JSON-number serialization |
| [0010](0010-decimal-json-number-serialization.md) | Decimals as JSON numbers in payloads | Accepted as the 1B direction (D1, 2026-12-17) | Opt-in `number.to_json_number` output type written as exact digits; default stays strings; scheduled for checkpoint 1B | Implementation reviewed in 1B |
| [0011](0011-strict-json-decoding.md) | Strict JSON decoding | Accepted (D1, 2026-12-17; PR #11 merged) | Own bounded parser; duplicate keys rejected at any depth; integers only; `-0` rejected; 1 MiB raw-input guard | Supersedes the ADR-0009 `-0` note |
| [0012](0012-flow-validation-architecture.md) | Flow validation architecture | Accepted with amendments A–G (D1, 2026-12-17; PR #11 merged) | PHP validator applies schema plus semantic rules; operand contracts; bare `item`; consistent canonical limits; provider boundary; strict option schemas | Draft validator in Phase 3 |
| [0013](0013-runtime-evaluation-semantics.md) | Runtime evaluation semantics (checkpoint 1B) | **Accepted** (D4: A, 2026-12-17, PR #16) | Condition missing and operand rules; template null and missing; transform pipeline checks; transformer details; `json_number` implementation; error construction (D5: C) | None |
| [0014](0014-payload-compilation-and-trace.md) | Payload compilation and the redacted trace (checkpoint 1C) | Accepted with corrections (D9 B, 2026-12-17; records D7 and D8) | One compiler for preview and delivery; node stages and missing-value policies; missing condition operands make rules false (D7); redacted trace with safe previews (D8); derived sensitivity, empty chains, literal fallbacks and a created-text budget (D9) | — |
| [0015](0015-storage-vault-and-key-rotation.md) | Storage, vault and key rotation (checkpoint 2A) | Accepted with corrections (D17 B, 2026-12-18, PR #20; records D13–D15) | XChaCha20-Poly1305 vault with derived keys, key IDs and context binding; previous-key rotation with cursor-paged, fenced batches (D13); session-locked, verified migrations; checked transactional publishing and revision ownership; credential rules and idempotent revocation; disposable integration site (D14) and scoped database sniff exclusion (D15) | Background rotation batches in 2C |
