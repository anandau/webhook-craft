# Admin UI and UX specification

Native WordPress React/TypeScript; public @wordpress components and DataViews/DataForm where compatible. No separate design framework. Prefer familiar WordPress spacing, typography, color tokens, keyboard navigation and RTL support. Use `wp-components` styles and scope custom CSS to the plugin root. No global admin CSS resets. This is a textual wireframe, not an implemented UI or final visual identity.

## Navigation
Webhook Craft > Flows, Delivery Logs, Credentials, Settings, System Health. Future: Templates / Playground when shipped. Flows is the landing page; no separate empty dashboard. Onboarding offers Create manually, and Create with AI only if Phase 7 and provider available. Synthetic sample flow stays disabled; no auto-send.

## Flows list
DataViews or compatible native fallback (ADR-0022). Approved redesign (product owner, 2026-12-25):
- **Summary cards** above the list: all flows, enabled, failing and with unpublished edits; the failing and unpublished cards appear only when their count is above zero, and when both are zero a green card says all flows are delivering normally. Each card opens its tab.
- **Tabs** All, Enabled, Disabled, Failing, Unpublished edits, each with its count; a tab with no flows is hidden unless it is the current one. A flow is **failing** when it is enabled and its newest live delivery ended without getting through (failed, uncertain, blocked or preparation failed; waiting, sending and cancelled are not). It has **unpublished edits** when it is published and has a saved draft; a draft equal to the published revision is not kept (removed on save and on publish, and once for drafts kept by earlier versions).
- **Columns:** On (a switch; off until the flow is published), Name, Status (Enabled, Failing or Disabled, with "Unpublished edits" or "Never published" and a Publish link when a draft is saved), When → Where (trigger and destination host), Last 7 days (live deliveries in any state and how many were not delivered, linking to the flow's deliveries), Last delivery (when, with the HTTP answer or the state; "Unknown" when the history could not be read), Updated (relative, with the full site-timezone date on hover).
- Search by name, filter by trigger; the server pages, sorts and counts. A line under the table says which flows the page shows ("Showing 21–40 of 48 flows").
- **Actions:** edit, duplicate, view deliveries, delete with confirmation. Duplicate makes a disabled, unpublished copy whose draft is the original's draft or published revision; credentials are referenced, not copied. Publishing from the list shows a confirmation that says whether the flow is on; a draft with problems is not offered and the editor is linked instead.
- Show active revision vs draft, integration unavailable, global pause, vault not ready. Do not expose URL secrets. Empty state explains trigger → payload → delivery and offers starter examples (see Add-flow wizard). No placeholder counts or actions.

## Add-flow wizard
Approved redesign (product owner, 2026-12-25; part 3). **Add flow** opens a wizard; the empty flows screen also offers starter examples (paid orders, new posts, new sign-ups, each only when its trigger is on the site) that open it with the trigger chosen. Later changes are made in the editor.
- **Steps**, in a bar that shows each finished step's summary and opens any step reached: Trigger (the site's triggers by source, with search; once chosen, the trigger card, its options and its data), Conditions (optional, with **Skip**), Payload, Destination (a URL is needed to go on), Delivery, Review.
- **Payload:** the trigger's single values as tick boxes, grouped by provider, each with the key it is sent as. Personal data starts unticked, and so does a field the trigger's synthetic sample has no value for, with a note (a field already ticked or unticked by hand keeps that choice). A key is the field without its provider (`billing_email`), or with it when two fields would share a key (`event_id`, `order_id`). A live preview shows the payload with synthetic sample data; it never sends. Renaming keys and formatting are done in the editor.
- **Review:** each part's summary with Change, the flow name (the trigger's name when left empty), and **Turn on sending now**, off by default. **Create flow** creates the flow with its draft in one request. With the box ticked and no problems, it is published and enabled; with problems it stays a draft and they are listed.
- **Done:** the outcome, then **Send a test now** (for a published flow; opens the editor with the test panel), **Open in the editor** and **Back to all flows**. When publishing or turning sending on fails, the flow's state is read back and shown (a draft, published but not sending, or sending); if it cannot be read, the screen says so and points to the editor. **Save as draft and exit** in the header creates the flow as it stands and opens it in the editor. Leaving otherwise asks first.

## Editor layout
Approved redesign (product owner, 2026-12-25; part 2a):
- **Header bar:** back to all flows; the name, edited in place; one status chip (Draft before the first publish, Live, or Live · edited while there are unpublished edits) that opens a short card naming the live revision and its date; "Unsaved changes" while edits are only on screen; a **Sending** switch (off until the first publish; publishing never turns it on); Preview; Save draft; **Publish** (first time) or **Publish changes**, with a menu of the rarer actions: Review edits, View live version, Revisions (N), Deliveries of this flow, Discard edits.
- **Publish changes** first shows the changes against the live revision, section by section (for example "Delivery: Attempts 3 → 5", "Payload: Added “phone”"; addresses by host only) and whether the flow is sending. **Discard edits** asks, then removes the saved draft so the editor shows the live revision again; the flow keeps sending it. **View live version** and **Revisions** are read-only.
- **Sections:** a list on the left (a row of tabs on narrow screens): Trigger, Conditions, Payload, Destination, Delivery, each with a one-line summary such as "Order paid", "Every event", "3 fields", the destination host and "Up to 5 attempts". Freely navigable, with the preview drawer. Invalid tabs display issue count; save draft permits incomplete fields while publish requires valid definition. Optimistic lock conflict offers reload or retain local draft for manual reconciliation. Warn before unsaved navigation.

### Trigger tab
Approved redesign (product owner, 2026-12-25; part 2b): the chosen trigger shows as a card (source, name, description) with **Change trigger…** (or **Choose a trigger…** on a new flow). The button opens a dialog listing the site's triggers by source, narrowed by a search box, with the current one marked. On a live flow the dialog first says that a new trigger changes which events send, that payload fields may need fixing, and that the live version is unchanged until publishing. After a change, a notice names the previous trigger and asks to check conditions and payload. The trigger's options follow the card, then a folded "Data this trigger gives you" list of its fields by provider, with personal data marked.

1. Source selector: WordPress, WooCommerce if active, later registered integrations. Show unavailable previously selected source as repair warning, never silently delete.
2. Event selector: searchable; descriptions clarify checkout submitted vs paid vs status transition.
3. Trigger settings rendered from schema: post type, from/to order status, etc. Actual options from catalog. Single trigger. If changing trigger invalidates fields, show affected paths, allow repair, prevent publish until valid.
4. Summary example: WHEN WooCommerce order changes from any status to Processing. Conditions are separate predicates. A manual test is not a live trigger.

### Conditions tab
Part 2b: the section starts with one choice, **Every event** or **Only events that match conditions**; choosing every event and back again restores the rules until the editor reloads. A rule's value, comparison and compared value sit in one row that wraps on narrow screens.

Default no conditions (match all); nested ALL/ANY groups with typed left/right nodes and compatible operators. Context field picker, literal input, add/remove/reorder rules; preview true/false/error and trace. Distinguish missing from null and false/zero. Conditions that fail cause no request. Avoid arbitrary expressions.

### Payload tab (hero experience)
Part 2b: the payload's own fields open as cards, one per field: its key, its source, each transformer by name in order ("Title (post.title) → Truncate → Uppercase"), the type it produces and a "Personal data" tag when the field is personal. Part 4 (formatting drawer): **Edit**, and **+ Add field** for a new field, open the field in a drawer on the right with the list still beside it. The drawer holds the field's key, its source, its **formatting steps** and what happens when its value is missing, and ends with **Sent as**. Each step shows its name, its options, the type it turns the value into and, from a preview of just this field on the trigger's first made-up sample (debounced; a preview never sends), its result on the sample. **+ Add a step** lists only the steps that take the value so far, under Text, Number, Date, List, Convert and Other, with search and a short example each, and says how many more need another kind of value. A step that cannot take the value it is given is marked in red with the reason, and **Insert "Convert to text" before this step** (or the conversion that fits) when there is one; until it is fixed the card says "Not sent: fix its formatting" and the sample preview stops before that step. A card whose field holds an invalid value or the step a preview failed at says "Needs attention". Per-step values come from synthetic samples only; real records keep the D8 trace (ADR-0014 §5 amendment, decision D18). Nested parts of a field (object entries, list items, map bodies) are still edited in place inside the drawer.

Tree/list editor; left/main structured rows, optional detail panel, responsive stacked fallback. Root type, keys, source mode (literal, field, template, object, array, map, filter), source/output types, transformer count, missing policy, errors. Field picker grouped by provider; only relevant scope. Search labels and stable field IDs. Show metadata sensitivity and availability; no unrestricted meta introspection. Nested object/array controls, map source and per-item builder, filter condition. Add/reorder/delete with keyboard equivalents. No reliance on drag-and-drop. Stable client row IDs not serialized in AST. Inline add transformer; filter catalog by accepted types; options dynamically rendered; show type transition, error index, intermediate values on preview. Explicit optional default/omit handling. Raw JSON mode, if shipped, is canonical AST import/export or safe parser, never independent evaluation.

Example tree:
```
order_number     [field: order.number]
customer         [object]
  name           [field: order.billing.full_name | trim]
  phone          [field: order.billing.phone | phone.normalize]
items            [map: order.items]
  name           [item.name]
  qty            [item.quantity]
product_summary  [map item template | collection.join]
```

### Destination tab
Static URL entry, HTTP method, body format, query/header entries, credential selector (write-only secrets managed separately). HTTPS default; validation server-side. Mask URL outside authorized editor. Show exact required content type and serializer constraints; GET no body. No sending when saving/publishing/previewing. AI suggestions for URL unresolved until human approval.

### Delivery tab
Timeout, max attempts, retry mode, idempotency warning, environment policy, note about asynchronous delivery. Explain uncertain outcome and manual replay. No false promise of exactly-once. Display warnings for credentials/environment/vault health. No auto-replay.

## Preview and test drawer
Choose synthetic sample first, optionally authorized existing source record with warning. Show condition trace, original values where authorized, intermediate field outputs, final typed payload, serialized body, masked request summary and structured validation issues. Preview never sends. Redacted by default; explicit sensitive reveal requires capability. Copy JSON obeys same authorization. Debounce or explicit preview, cancel stale responses. Separate Send Test confirmation with destination and sample, permission checks and single attempt; never conflate HTTP acceptance with final receipt. No live data in AI prompts by default.

## Delivery history
DataViews with server pagination; filter time, flow, status, test/live. Detail: source safe ID, revision, safe error, masked endpoint, attempt timeline, retry due, redacted payload/response when retained. Reveal authorized sensitive content only. Cancel pending; replay requires duplicate-risk acknowledgement; unavailable after erasure/retention. Distinguish preparation failure, skipped, queued, sending, retry, accepted, permanent failure, uncertain and blocked according to canonical architecture state enum. No bulk replay MVP.

## Credentials/settings/health
Credential name/type/rotation/status; secret write-only. Setup guide for master key, pause, retention, environment/clone warning, privacy exporter/eraser, scheduler health, migration warnings, safe support export. No external telemetry. Confirm destructive actions. Screen-reader announcements, focus restoration for modals, accessible labels, error summary links, no color-only status. Test loading/empty/error/permission denied states.

## AI interactions (Phase 7)
Create with AI: request text → clarify or candidate disabled draft → assumptions and unresolved mappings → preview/validation → diff → Apply to draft. No generated code and no auto-publish. Field-level Ask AI: describe output → proposed chain → validate types → preview synthetic sample → accept. Display provider name, privacy/cost disclosure and opt-in, no API keys in prompt. Settings (7A, D94): an *AI assistant* card with the disclosure (what is sent, that the provider may charge, 10 requests an hour per administrator, no text kept) and the state in plain words: needs WordPress 7.0, AI turned off for the site, no provider in Settings › Connectors, off, or on with the provider's name. Its switch, off by default, appears once WordPress, the site and a provider allow the assistant (ADR-0032). AI unavailable or error never blocks manual editing. Later: API import/diagnose via separate threat model and permissions. No live model calls in ordinary configuration autosave or normal webhook dispatch.
