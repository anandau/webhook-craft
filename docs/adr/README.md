# Architecture decision records

Short records of decisions that refine or clarify `ARCHITECTURE.md`. ADRs do not silently
change the architecture: anything that departs from it is marked **Proposed** and needs
product-owner approval.

Following the Phase 0 review, every ADR below is **Proposed**. The review recommends accepting the listed decisions, but none is approved until the product owner says so.

| ADR | Title | Status | Phase 0 review recommendation |
|---|---|---|---|
| [0001](0001-platform-compatibility-and-toolchain.md) | Platform compatibility and toolchain | Proposed; floors provisional | Keep PHP 8.1 / WP 6.6 floors and WooCommerce 9.0 as the optional floor; keep Jest (no Vitest in Phase 0); defer DataViews to Phase 3; no runtime mbstring |
| [0002](0002-master-key-provisioning.md) | Master key provisioning | Proposed | Keep external key provisioning for the MVP; key rotation in Phase 2 |
| [0003](0003-event-capture.md) | Event capture timing | Proposed | Synchronous bounded capture and asynchronous durable delivery; envelope byte limits |
| [0004](0004-outbox-and-retry-semantics.md) | Outbox and retry semantics | Proposed | Conservative retry semantics |
| [0005](0005-ai-and-agent-exposure.md) | AI and agent exposure | Proposed | Optional, permission-controlled AI integration |
| [0006](0006-release-packaging.md) | Release packaging | Proposed | No change |
| [0007](0007-ast-v1-schema-interpretations.md) | AST v1 schema interpretations | Proposed | Publish-only schema with non-empty groups and recursive reserved keys; `X-Webhook-Craft-Delivery-Id` proposed instead of `X-Payload-Engine-Delivery-Id` |
| [0008](0008-typed-value-representation.md) | Typed value representation (objects and datetimes) | Proposed | Entry-list objects with string keys; strict RFC3339 |
| [0009](0009-numeric-precision-contract.md) | Numeric precision contract | Proposed | Safe-integer configuration numbers; decimals and large IDs as strings; no floats |
