# ADR-0014: Payload compilation and the redacted trace (checkpoint 1C)

- Status: **Accepted with corrections** by product-owner decision D9 (B), 2026-12-17. Sections 3 and 5 record decisions D7 and D8 (given before implementation). D9 accepted the ADR with the corrections from the Codex review of PR #18 at `b0db1db` (findings F1–F5): derived sensitivity through maps and filters, empty transform chains, literal fallbacks, a bounded budget for created text, and the full D8 trace attributes. They are part of sections 2 and 5 below.
- Date: 2026-12-17
- Relates to: ARCHITECTURE.md §6.3, §7.2, §9, §12 and §16 A; ADR-0007 (AST v1), ADR-0012 (validation), ADR-0013 (runtime semantics); `docs/PHASE_1_PLAN.md` checkpoint 1C.

## Context

Checkpoint 1C connects the 1A resolver and validator with the 1B transformers, templates and conditions into one compiler. Two questions were not settled by the approved documents:

- **Missing condition operands.** The validator (PR #14) let condition operands inherit the flow-wide `missing_value_policy`, which defaults to `error`. Applied at runtime, a missing field in a condition would then fail the evaluation, so `exists` could never be false and `not_equals` on a missing field would error. ARCHITECTURE.md §9 says that a missing value makes every comparison false.
- **What the trace may contain.** §12 says that previews redact sensitive fields and transformation intermediate results by default, with reveal behind a capability. The 1A trace held no values at all.

The product owner decided both before implementation (decisions D7 and D8). This ADR records them with the compiler semantics that follow from ARCHITECTURE.md §7.2.

## Decision

### 1. Compilation

1. `Engine\Payload\FlowCompiler::compile()` validates the definition against the current catalog first. An invalid definition is `webhook_craft_definition_invalid` at the root, and nothing is resolved.
2. The event must belong to the flow's trigger (`webhook_craft_trigger_mismatch` at `/trigger/id`).
3. Conditions are evaluated before the payload. `conditions: null` matches every event. Unmatched conditions compile no payload, so payload fields are never resolved (§6.3).
4. Root fields are resolved through one resolver per compiler, memoized per event, so several flows compiled for the same event share their reads.
5. The result is a typed payload and the highest sensitivity of the data it was derived from. Serialization belongs to the request planner (Phase 2); JSON bodies use `JsonSerializer::for_payloads()`.
6. Errors are evaluation exceptions with a stable code and a JSON Pointer. No partial payload is returned.

### 2. Nodes

Each node is evaluated in three stages, in the same order as the validator's type inference:

1. **Its own value.** `literal` returns its JSON value exactly and is never interpolated. `field` returns the typed resolver result. `template` follows ADR-0013 §2. `object` keeps entry order, and `{}` stays `{}`. `array` keeps item order, and `[]` stays `[]`. `map` evaluates its body once per source element, in order. `filter` keeps the source elements whose condition holds, in order.
2. **Its `transforms`**, as ADR-0013 §3 describes. An empty `transforms` list is the same as none.
3. **Its missing-value policy**, if the value is still missing:
   - `error` is `webhook_craft_value_missing` at the node;
   - `null` gives null;
   - `omit` leaves out the object entry;
   - `default` gives `default_value`.

   A fallback (`null` or `default_value`) is a literal. It carries no element declaration of the absent field, so a map over `default_value: [1]` for a missing string-list field iterates integers, as the validator's union type allows (ADR-0012 amendment G). It keeps the node's sensitivity.

   A node without `on_missing` inherits the flow-wide policy, except a condition operand (section 3).

Further rules:

- `omit` exists only for object entries, so array items never shift.
- The source of a map or filter is evaluated in the enclosing scope and must be a list (`webhook_craft_collection_source_not_list`).
- `item`, `item.<field>` and `index` refer to the innermost map or filter. Root fields stay available.
- A list's declared element type and schema come from its field declaration. They survive a filter and an empty transform chain. Any executed transform step, a map, or a fallback drops them, as in ADR-0012. For a list with no declaration (a literal), the bare `item` takes the element's own type, which the validator has already constrained.
- **Budget.** Every node consumes one operation and one level of depth from the shared budget. Every field read consumes one more. Map and filter check the 500-element limit before iterating, and nested iteration shares the 5,000-operation budget.
- **Data budget.** Text the evaluation creates is charged to a shared byte budget before it is kept: every rendered template and every string-backed scalar a transform step returns (text, decimals, JSON numbers and datetimes, measured by their raw string length), at any depth of iteration. The limit is `FlowSchema::MAX_EVALUATION_DATA_BYTES`, 4 MiB (eight times the 512 KiB encoded-body limit), provisional like the other limits. Exceeding it is `webhook_craft_data_budget_exceeded` at the template or the transform step, before the text is retained. Values read from fields and literals are not charged: the provider and the stored definition already bound them, and copying them into a list shares the same string. The encoded-body check of the request planner (Phase 2) stays a separate, final check.
- **Sensitivity.** A node's sensitivity is the highest sensitivity of the data it was derived from (ADR-0012 amendment D):
  - a field's contained sensitivity;
  - the highest of a template's references;
  - the highest of an object's or array's parts;
  - a map: its source and every body it evaluated, so a map over personal data is personal even when its body reads only `index`;
  - a filter: its source and every condition operand it evaluated, since which elements are kept reveals the data the condition compared.

  Transforms and fallbacks keep the sensitivity they started with. Flow conditions decide whether a payload exists, not what it contains, so they add nothing to the payload's sensitivity.

### 3. Missing condition operands (decision D7: "§9 wins")

1. A missing operand reaches the operator, so the rule is false (ADR-0013 §1.1): `exists` is false, and `not_equals` is false.
2. The flow-wide `missing_value_policy` applies to payload nodes only, including nodes nested inside an operand, but not to a rule's operand node itself.
3. An operand that sets `on_missing` explicitly applies it: `null` and `default` give a value to compare, and `error` fails the evaluation.
4. The validator infers operand types the same way. An operand without `on_missing` adds no null for the flow-wide policy, so `order.number equals null` under a flow-wide `null` policy is now `webhook_craft_operands_incompatible`. This is a deliberate change to the operand inference merged in PR #14. Filter conditions follow the same rules.

### 4. Pilot fixture

The canonical pilot flow and its expected output are unchanged. `phone.normalize` runs on a test-only fixture double (decision D6, `docs/PHASE_1_PLAN.md`), and every other step runs on the real 1B transformers and operators. The expected payload is compared byte for byte after canonical serialization. The expected trace is `tests/Fixtures/expected/order-pilot.trace.json`.

### 5. The trace (decision D8: "safe previews")

Entries hold a JSON Pointer, a step name and scalar attributes. The steps are:

| Step | Recorded at | Attributes |
|---|---|---|
| `field.resolved` | each field read (`ref`, or the template) | reference kind, whether missing |
| `transform.applied` | each executed step | transformer ID, output type and sensitivity, **never the value** |
| `transform.skipped` | each step skipped for a missing input | transformer ID, type `missing` and sensitivity |
| `missing.policy` | each node whose value was still missing | the policy applied and the sensitivity |
| `node.evaluated` | each node, after its policy | kind, the value description below (type `omitted` with the sensitivity for an omitted entry), and the element `index` inside a map or filter |
| `collection.iterated` | each map or filter | kind, source size, output size |
| `condition.rule` | each evaluated rule | operator, result, and which operand was missing |
| `condition.skipped` | each child not evaluated because its group short-circuited | none |
| `condition.group` | each group | mode, result |
| `conditions.evaluated` | `/conditions` | whether the flow matched |

How a node's final value is described (`Engine\Evaluation\TraceValue`):

- Every value records its type and sensitivity, including a missing value (type `missing`). Lists and objects add their size only.
- A **standard-sensitivity scalar** adds a preview: its text, cut to 64 code points and followed by `…` when cut. Text that is not valid UTF-8 gets no preview.
- A **personal** value is never previewed. It is marked `redacted`.
- **Intermediate transform results** carry their type and sensitivity only (for made-up sample data, see the amendment below).
- Revealing personal values needs a capability and an explicit request. That is added outside the engine in a later phase (ARCHITECTURE.md §12, §13), not in 1C.

The trace is bounded by `FlowSchema::MAX_TRACE_ENTRIES` and is deterministic for the same definition, event data and context.

#### Amendment: step values for made-up sample data (product owner, 2026-12-25; decision D100)

The payload field drawer (issue #48, part 4) shows the value after each formatting step. The product owner chose "values with sample data only": a trace may show values only when the preview runs on a **synthetic sample**, which holds no real customer data.

- `EvaluationTrace` takes a `shows_values` flag. `PreviewFlow` sets it only for a synthetic sample, and never when withholding for the agent tools.
- With the flag on, `transform.applied` also carries the step's result, described as for a node's final value. `TraceValue::describe` then previews personal scalars too, under the same 64-code-point cut. Lists and objects still add their size only.
- With a real record, nothing changes: D8 applies as written above. Steps show their type only, and personal values stay redacted, even when the payload itself is revealed.
- Live delivery has no trace, so it is not affected.

## Consequences

- Preview and live delivery share one compiler. A preview runs the same code with a trace attached.
- A flow whose condition reads an optional field no longer fails when the field is absent. It simply does not match. Authors who want the failure set `on_missing: "error"` on that operand.
- Validated flows that relied on an inherited `null` policy to compare an operand with null become invalid at publish. Publishing such a flow now reports `webhook_craft_operands_incompatible`. The fix is to set `on_missing: "null"` on the operand. No published flows exist yet.
- The pilot fixture must pass unchanged with the real `phone.normalize` in Phase 4, when the fixture double is removed.
- A flow whose templates or transforms create more than 4 MiB of text fails with `webhook_craft_data_budget_exceeded`, even when a later step (such as `collection.count`) would shrink the result to a small body. The intermediate data budget and the encoded-body limit apply independently.
