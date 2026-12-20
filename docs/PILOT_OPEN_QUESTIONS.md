# Pilot: open provider-contract questions

Status: open. Checkpoint 4C (`docs/PHASE_4_PLAN.md`, criterion 6), from ARCHITECTURE.md §19 and `docs/PRODUCT_SPEC.md` (Pilot: The Marwadi Store).

The plugin can already build and freeze the §16 A payload from a real WooCommerce order. The checkout browser tests prove this on the classic and the block checkout. Nobody has yet seen the receiving side. No real store, Pabbly account, Chatflow account or live endpoint was used to build the pilot. The §16 A payload is an assumed shape, not a provider contract. Every answer below must come from the store owner or the provider's own documentation, and be recorded here, before any live traffic (ROADMAP.md, "Before production").

## 1. Pabbly Connect field mapping

The current assumption is the §16 A body. It is JSON with these keys:

- `order_number` as text;
- `customer_name`;
- `phone` in E.164 form, such as `+919876543210`;
- `total` as a decimal string, such as `"849.00"`;
- `currency`;
- `items` as a list of `{name, qty}`;
- `product_summary` as text with one line per item.

Open:

- Which keys does the store's Pabbly workflow actually read, and under which names?
- Can the workflow take a nested list (`items`), or does it need flat fields or only the joined `product_summary`?
- Does it want numbers or text for `total` and `qty`? Are line breaks in `product_summary` kept through to the message?
- Which phone format does the next step need: `+91…` or digits only? The `phone.normalize` converter offers both.
- Does the receiver need the payment method in the body? The §16 A body leaves it out, though ARCHITECTURE.md §1 lists it.

## 2. Which event to send on

Built so far:

- `wc.order.submitted`: the order was placed. This is not payment.
- `wc.order.paid`: payment completed.
- `wc.order.status_changed`: a status changed, with optional "from" and "to" selectors.
- `wc.order.completed` and `wc.order.cancelled`.

Open:

- Should a cash-on-delivery order notify on submission, or when it reaches processing?
- Should a prepaid order notify on submission or only once paid?
- Which statuses after the first should also notify (completed, cancelled, refunded)? Each needs its own flow.
- How do we make sure two triggers never send the same order twice? ARCHITECTURE.md §16 says to set up only the intended flow.

## 3. Pabbly Chatflow, if called directly (§16 E)

A direct call is a plain HTTP request with a stored credential. Open:

- How does the API authenticate: a bearer token, an API-key header, or something MVP does not support, such as a request signature or OAuth? If unsupported, the pilot stays on Pabbly Connect.
- What are the template identifiers, the order of the template variables, and the phone format?
- What does the API answer on success, on a rejected template and on a rate limit? This decides which outcomes count as delivered, failed or unknown.

## 4. Receiver behaviour that affects delivery

Open:

- Does the receiver accept an idempotency key, or remove duplicates itself? MVP does not promise exactly-once delivery. The default `safe_only` retry mode leaves an unknown outcome for manual review rather than resending.
- Response time and timeout: will the receiver answer within the flow's timeout (15 seconds by default)?
- Which host will the webhook URL use? The endpoint policy allows only public HTTPS addresses. Before live traffic, a controlled test must confirm address pinning against the real endpoint (ADR-0018).

## 5. Volume and cost

Open:

- How many orders a day, and at what peak?
- Which Pabbly steps are billable tasks? Formatting done inside Pabbly may not be billable, so savings must be measured, not promised (PRODUCT_SPEC.md: baseline and after).

## How these get answered

1. The store owner shows the current Pabbly workflow and the provider documentation. Answers are recorded in this file, with the date and source.
2. Flows are recreated on a staging copy of the store and sent to a controlled endpoint first.
3. The product owner explicitly approves the live endpoint and any traffic limits. Until then, the plugin stays on sites that never send.
