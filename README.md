# Webhook Craft

A WPVibes product. An AI-ready, WordPress-native outbound webhook builder and data transformation engine.

**Status:** Phase 0 (foundation) is complete and accepted (PR #10). Phase 1 checkpoint 1A (core engine foundation) is merged (PR #11); checkpoints 1B and 1C are not started. No installable release is available yet. See `docs/IMPLEMENTATION_STATUS.md` and `docs/DEVELOPMENT.md`.

## Development

The V2 specification is the source of truth. The complete V2 development package is committed. Start with `START_HERE.md`, `AGENTS.md`, `ARCHITECTURE.md`, and the documents in `docs/`.

First implementation task: [Phase 0 — Project foundation](https://github.com/anandau/webhook-craft/issues/1). The [development backlog](https://github.com/anandau/webhook-craft/issues) tracks Phases 0–8. Later phases require separate review and authorization.

Implementation is milestone-based. Use a separate branch and pull request for each authorized phase. Record actual test results and blockers; do not deploy, publish, or send live webhooks without explicit approval.

WordPress is the core dependency; WooCommerce and AI are optional. The proposed admin stack is React, TypeScript and WordPress packages.
