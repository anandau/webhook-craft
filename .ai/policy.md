# Human approval policy (approved by the product owner)

## Agents may proceed on their own, within the active, authorized task
- Routine implementation decisions.
- Bug fixes and regression tests.
- Code-quality improvements.
- Fixing CI failures.
- Refactoring within the accepted architecture.

## Product-owner approval required (write a decision request and wait)
- Changes to product scope.
- Changes to accepted architecture or accepted ADRs.
- New significant runtime dependencies.
- Changes to security or privacy policies.
- Free versus Pro feature decisions.
- Starting a development phase or checkpoint that is not approved below.
- Production deployment or public release.
- Unresolved disagreement between implementer and reviewer.

## Approved phases and checkpoints
- **Phase 0** (issue #1): complete. Accepted on 2026-12-16 through PR #10.
- **Phase 1** (issue #2), **checkpoint 1A**: authorized. In progress as PR #11.
- Phase 1 checkpoints **1B and 1C**: not yet authorized. Pending decision D2 (the checkpoint plan in `docs/PHASE_1_PLAN.md`, PR #11).
- **Phases 2–8** (issues #3–#9): not authorized.
- Only the product owner adds approvals to this list. Per `AGENTS.md`, stop for review at the end of each phase or checkpoint.

## Operating rules
- Independent Codex review is mandatory. A review applies only to the exact commit in its `sha=`; any new push needs a new review.
- All required CI checks must pass on the head commit before merge.
- At most **3** automatic review-correction rounds per PR, and at most **3** consecutive CI-fix attempts. After that, stop and ask the product owner.
- One active implementation task per repository.
- **Only the product owner merges** (squash by default), when CI is green and the latest review is `approved` for the current head:
  `gh pr merge <PR> --squash --match-head-commit <sha>`
- Never force-push, rewrite published history, or change branch protection.
- Decisions are recorded only from the product owner's own words (`/ai-decision`). An agent never approves its own request, and an advisory recommendation is not an approval.
- Pause and ask when anything is exceptional, blocked, disputed or unclear about authorization.

_Agents must not edit this file._
