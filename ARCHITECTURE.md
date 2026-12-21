# Webhook Craft for WordPress
## Product architecture and implementation specification

**Publisher:** WPVibes  
**Status:** Proposed architecture, v2.0 | 16 December 2026  
**Audience:** AI coding agents, plugin engineers and reviewers  
**Product name:** Webhook Craft (frozen internally; public slug and trademark clearance pending)

This is a build specification, not a claim that code already exists. RFC-style MUST/SHOULD/MAY indicate mandatory, recommended and optional behavior. Proposed defaults are engineering decisions pending product approval. The MVP must remain useful on a WordPress installation without WooCommerce.

## 1. Product definition

Webhook Craft converts WordPress events and related data into integration-ready outbound HTTP requests. A user configures an event, optional conditions, a typed payload, transformations and an HTTP destination. The engine captures the event, resolves data, evaluates rules, compiles a request, persists a durable delivery record, and dispatches it asynchronously. It exposes previews, delivery history, retries and developer extension contracts.

### 1.1 Reference use case

A WooCommerce store that notifies customers through an automation platform such as Pabbly Connect or Pabbly Chatflow. On an order event, prepare a payload containing customer name, normalized phone, order number, currency/total, payment method and formatted line items. Send it to a user-provided Pabbly Connect webhook; alternatively, configure a direct Chatflow API request using the actual provider specification and credentials. The direct request is generic HTTP, not a built-in Chatflow integration in MVP. Never assume an example endpoint or template shape is a valid provider contract. This use case is validated with synthetic fixtures only; no live-site pilot is planned (decision D65).

### 1.2 Product boundaries

| MVP | Later, after validation | Explicit non-goals for MVP |
|---|---|---|
| WordPress and WooCommerce triggers | Forms, LMS, memberships, ACF-specific providers | Incoming webhooks |
| Typed payload builder; nested objects and arrays | Reusable named schemas, profiles, templates | Multi-step automation/DAG builder |
| Registered data fields; pure converter chains | Advanced joins, grouping, aggregate data | General-purpose expression language or PHP eval |
| AND/OR rules; comparisons | Scheduled exports and batch jobs | Bidirectional synchronization |
| JSON, form, query and text HTTP requests | XML/multipart, OAuth refresh, multiple endpoints per flow | CRM/ERP connectors as a prerequisite |
| Authentication, async delivery, retries and manual replay | Advanced monitoring and rate limits per customer | Cloud processing, per-execution metering |
| Preview with existing records or fixtures | Template marketplace, agency sync | Public-facing scripts or UI |

A flow has exactly one trigger and one destination. Multiple flows can independently subscribe to the same event. There is no dependency between flows. No inbound event endpoint, no branching action workflow, no arbitrary SQL/code in settings. Pure data transforms perform no network or database I/O.

### 1.3 Success criteria for the reference use case

- Configure order notification without writing PHP or processing the line items externally.
- Send valid nested JSON with correctly typed values, normalized phone, formatted amounts and item summary.
- Checkout never waits for outbound HTTP; the order is not rejected because an integration fails.
- Recover retryable failures; expose uncertain outcomes without pretending delivery is exactly-once.
- Run on WordPress without WooCommerce, sending a post-published or user-registered event.
- Measure checkout latency and delivery outcomes. Savings in external workflow steps or billable tasks are not promised.

## 2. Stack and conventions

- PHP >= 8.1, WordPress >= 6.6 as provisional MVP floors. WooCommerce >= 9.0 optional; test minimum and current stable versions before declaring support. Do not treat these floors as current version numbers. Confirm dependency platform requirements before implementation.
- GPL-2.0-or-later; namespace `WPVibes\WebhookCraft`; Composer PSR-4 autoloading. Use explicit constructor injection and a small composition root. No service locator in domain code. No framework dependency for core.
- Prefix PHP globals, options, capabilities, cron/action names and tables with `webhook_craft` or `webhook_craft_`. REST namespace `webhook-craft/v1`; text domain and proposed slug `webhook-craft`.
- React via `@wordpress/element` + TypeScript (strict) + `@wordpress/data` + `@wordpress/scripts`, using a single admin mount. WordPress REST API and cookie nonce auth. No jQuery, no frontend assets, no remote JS/CDN. Bundle locally; load only on plugin pages. Internationalize PHP and JS; all user-facing strings translatable. Use accessible keyboard-first controls.
- WPCS via PHPCS (document any necessary exceptions), PHPStan, PHPUnit, ESLint, TypeScript type checks, Jest via wp-scripts and Playwright for admin end-to-end tests. Composer and npm lockfiles committed. Build reproducible release zip, excluding dev dependencies and source-only tooling.
- Use UTC in storage and RFC3339 for exchanged timestamps; display using WordPress locale/timezone. Never use floating-point for financial arithmetic; represent money as decimal strings and use an exact decimal library or integer minor units with explicit scale. Do not assume all currencies have two decimal places.
- WordPress REST controllers, WordPress HTTP API, Action Scheduler (bundle a compatible version using documented loading mechanism; cooperate with WooCommerce or another installed copy). Scheduler abstraction in application layer; no direct Action Scheduler calls in domain.
- No direct WooCommerce order-table reads. Use WC CRUD getters and `wc_get_order()`/`wc_get_orders()`; declare HPOS compatibility only after tests pass.
- Per-site storage in multisite; no cross-site data access. MVP supports individual site activation; block or explicitly document unsupported network activation until migration/queue tests cover it. No SaaS account or remote telemetry. Ordinary executions have no external dependencies beyond configured destinations; optional AI configuration has separately consented model calls (see §21).

### 2.1 Native WordPress admin build

Use `@wordpress/scripts` with explicit `--source-path=admin/src --output-path=assets/build` or an equivalent verified entry configuration. Consume generated `index.asset.php` for script dependencies and version; enqueue only on plugin screens. Use `@wordpress/components`, `@wordpress/i18n`, `@wordpress/icons`, `@wordpress/api-fetch`, `@wordpress/element`, and `@wordpress/data`. Use public APIs only. Use DataViews/DataForm from `@wordpress/dataviews/wp` where compatible, with server-side pagination/filter/sort and `wp-components` stylesheet dependency. Provide a native components fallback if the supported WordPress matrix cannot support the chosen package version. Verify actual package exports, styles and dependencies; do not assume every npm package is a core script handle. Do not bundle duplicate React or load the block editor. Pin packages/lockfiles and test the actual minimum core version. Use `wp_set_script_translations`. No persistent browser storage of sensitive configuration. `wp-scripts` provides builds and Jest; add `tsc --noEmit`, PHPCS, PHPStan and PHPUnit, Playwright, and wp-env or equivalent clean WP test environment.

Keep base plugin floors provisional (PHP 8.1 / WP 6.6); feature-detect Abilities API on supporting WordPress versions and the AI Client separately. Do not backport core APIs or require AI for base activation. Verify actual platform versions in Phase 0 and raise the floor only with a documented product decision.

## 3. Architecture overview

```mermaid
flowchart TD
    A[WordPress or optional integration hook] --> B[Trigger adapter and event normalizer]
    B --> C[Flow matcher: active published revisions]
    C --> D[Capture planner and data resolver]
    D --> E[Conditions on captured data]
    E -->|match| F[Typed payload compiler and converters]
    E -->|no match| G[Skipped outcome / minimal record]
    F --> H[Request planner: freeze body and destination]
    H --> I[Durable outbox delivery row]
    I --> J[Action Scheduler: ID only]
    J --> K[Claim delivery and policy checks]
    K --> L[Credential resolver and safe HTTP transport]
    L --> M[Classify response and persist attempt]
    M -->|retryable| J
    M -->|terminal| N[History / manual replay]
    O[Admin editor and REST API] --> C
    O --> P[Dry-run preview service]
    P --> D
    P --> F
    P --> H
    Q[Watchdog / reconciliation] --> I
```

The event adapter captures the necessary values and compiles the immutable outbound body before queueing. This prevents a retry from seeing edited order data or a changed flow. No network requests are permitted on the event path. Keep capture bounded, resolve only referenced fields, use getters and caches, and defer expensive enrichment to a later explicitly documented capture mode. If a required value is unavailable, record a preparation failure rather than silently sending a wrong payload. Durable persistence is a best effort inside a normal WordPress hook; no claim of transactional atomicity with the source application's database writes. See §11 for crash windows.

### 3.1 Modules and dependencies

| Module | Responsibility | Depends on |
|---|---|---|
| Domain | Value objects, AST, registry interfaces, execution outcomes | PHP only |
| Application | Flow lifecycle, dispatch orchestration, preview, replay, retention | Domain contracts |
| Engine | Rule evaluator, resolver, compiler, transformations, validation | Domain contracts |
| Integrations | Hook registration, typed field definitions, snapshot extraction, sample loading | WordPress/Woo APIs, registry contracts |
| Infrastructure | SQL repositories, schema migration, HTTP, encryption, scheduling, locks | WP APIs, application ports |
| Admin/REST | Settings, pages, capabilities, request DTOs, REST responses | Application services |

Core never imports WooCommerce. Integration registration is conditional on its dependency being available. If an integration disappears, existing configuration remains intact; affected flows report unavailable and cannot publish/run until fixed. Already frozen deliveries may be sent if still enabled, authorized and their credentials exist; no plugin-specific provider is needed for transport.

## 4. Repository layout

```text
webhook-craft/
  webhook-craft.php             # metadata, activation, bootstrap
  uninstall.php                  # explicit opt-in cleanup
  composer.json / composer.lock
  package.json / package-lock.json
  phpcs.xml.dist / phpstan.neon / phpunit.xml.dist
  tsconfig.json / jest.config.js (only if needed)
  readme.txt / LICENSE / AGENTS.md
  src/
    Bootstrap/{Plugin,Container,ServiceProvider}.php
    Domain/
      Contracts/{Trigger,DataProvider,Transformer,Operator,Transport,Queue,Clock}.php
      Event/{EventEnvelope,EntityReference}.php
      Flow/{Flow,FlowRevision,FlowDefinition}.php
      Data/{ValueType,FieldDefinition,DataValue,MissingValue}.php
      Payload/{Node,CompiledPayload}.php
      Delivery/{Delivery,DeliveryStatus,PreparedRequest,AttemptResult}.php
    Application/
      Flow/{CreateFlow,SaveDraft,PublishFlow,DisableFlow,DeleteFlow}.php
      Execution/{EventDispatcher,CapturePlanner,PrepareDelivery,ExecuteDelivery}.php
      Preview/{PreviewFlow,SendTest}.php
      Delivery/{ReplayDelivery,CancelDelivery,ReconcileQueue,PruneHistory}.php
      Credentials/{CreateCredential,RotateCredential,DeleteCredential}.php
    Engine/
      Registry/{TriggerRegistry,ProviderRegistry,TransformerRegistry,OperatorRegistry}.php
      Data/{Resolver,ResolutionContext,ReferenceParser,TypeValidator}.php
      Conditions/{Evaluator,Operators/}.php
      Payload/{Compiler,NodeValidator,TemplateInterpolator,Serializer}.php
      Transform/{Text/,Number/,DateTime/,Collection/,Utility/}.php
    Integrations/
      WordPress/{Module,Triggers/,Providers/,Samples/}.php
      WooCommerce/{Module,Triggers/,Providers/,Samples/}.php
    Infrastructure/
      Database/{Migrator,Schema,Repositories/}.php
      Http/{WordPressTransport,EndpointPolicy,ResponseClassifier}.php
      Queue/{ActionSchedulerQueue,Watchdog}.php
      Security/{CredentialVault,Redactor,CapabilityPolicy}.php
      Privacy/{Exporter,Eraser}.php
      System/{SystemClock,Logger}.php
    Admin/{Menu,Assets,Capabilities}.php
    Rest/{Routes,FlowsController,CatalogController,PreviewController,DeliveriesController,CredentialsController,SettingsController,HealthController}.php
    CLI/{Commands}.php
  admin/
    src/{index.tsx,App.tsx,api/,stores/,types/,components/,views/,i18n/}
    src/components/{payload/,transforms/,conditions/,delivery/,shared/}
    tests/
  assets/build/                  # generated production assets
  tests/{Unit,Integration,Fixtures,E2E}/
  docs/{architecture,adr,examples}/
  vendor/                        # production dependencies in zip
```

File layout is a guide, not a requirement to create empty classes. Use one logical class per file. Ship only working, tested capabilities in registry/UI.

## 5. Domain and extension contracts

Use immutable DTOs/value objects where possible. The following signatures are normative intent; adjust namespaces/imports without altering semantics. Core interfaces must not reference `WP_Post`, `WC_Order`, `WP_Error` or global functions. Infrastructure wraps platform exceptions in typed domain/application errors.

```php
interface TriggerInterface {
    public function definition(): TriggerDefinition;
    public function subscribe(EventSinkInterface $sink): void;
    public function sample(SampleReference $reference): EventEnvelope;
}
interface EventSinkInterface {
    public function emit(EventEnvelope $event): void;
}
interface DataProviderInterface {
    public function definition(): ProviderDefinition;
    public function supports(EventEnvelope $event): bool;
    public function resolve(string $fieldId, ResolutionContext $context): DataValue;
}
interface TransformerInterface {
    public function definition(): TransformerDefinition;
    public function validateOptions(array $options): void;
    public function transform(DataValue $input, array $options, TransformContext $context): DataValue;
}
interface ConditionOperatorInterface {
    public function definition(): OperatorDefinition;
    public function evaluate(DataValue $left, ?DataValue $right): bool;
}
interface TransportInterface {
    public function send(AuthorizedRequest $request): AttemptResult;
}
interface QueueInterface {
    public function enqueue(int $deliveryId, DateTimeImmutable $dueAt): void;
    public function cancel(int $deliveryId): void;
}
interface ClockInterface { public function now(): DateTimeImmutable; }
```

`EventEnvelope`: UUID event ID, stable trigger ID, UTC occurrence time, source entity reference(s), small typed context map, optional adapter-provided dedupe key, correlation ID. No serialized WP/WC objects, closures, secrets or full order dump. A synchronous provider context may cache loaded objects in memory; it is not serialized. Sample events are tagged `sample` and never reach live dispatch.

`FieldDefinition`: stable canonical field ID, translated label, group, type, nullable, sensitivity, available triggers, optional collection item schema and description. Fields may be sensitive, e.g. email/phone/address; no dynamic unrestricted meta exposure. `DataValue` distinguishes missing, null, empty string, false and zero. Supported types: string, integer, decimal (canonical string), boolean, datetime (RFC3339), null, object, array; missing is an internal sentinel, never serialized. Lists have contiguous indexes, object keys are strings. Type information survives resolver and transform steps. `TransformContext` includes locale, timezone, clock and bounded evaluation context, no transport or repositories.

### 5.1 Registry lifecycle and extension API

During bootstrap, construct registry objects and register built-in modules. Fire `do_action('webhook_craft_register_integrations', $registrar)` after plugin dependencies are available, then freeze registrations for the request. The registrar exposes `registerTrigger`, `registerProvider`, `registerTransformer`, `registerOperator`; reject duplicate stable IDs and inconsistent field schemas. Third-party PHP code can register trusted providers/transformers through these public interfaces; users cannot upload executable converters through the admin. Catalog generated server-side from registered definitions; no client-only hardcoded list.

Public hooks, stable after 1.0: `webhook_craft_event_dispatched` (safe metadata only), `webhook_craft_delivery_completed` (ID/outcome/status only), `webhook_craft_delivery_failed` (safe error code). Avoid exposing raw secrets or PII through generic hooks. Guard recursive dispatch of plugin-internal writes and cap execution per request. Define API compatibility policy: new fields optional, old IDs preserved; incompatible behavior requires new version/ID and explicit migration. Extensions must follow same security and performance requirements; PHP extension code is trusted like any installed plugin.

## 6. Event and data model

### 6.1 Trigger catalog (MVP)

| Stable trigger ID | Hook strategy | Semantics and safeguards |
|---|---|---|
| `wp.post.published` | `transition_post_status` | Only transition from non-publish to publish, including republish; exclude revisions/autosaves; post types configurable |
| `wp.post.updated` | `post_updated` | Existing post update, exclude revisions/autosaves; selectable types; no duplicate from `save_post` |
| `wp.user.registered` | `user_register` | Newly registered user; use safe fields available at hook time; meta may not yet be written |
| `wp.comment.approved` | `comment_post` for initially approved + `transition_comment_status` for later approval | Emit only real approval, not spam/trash; test no double-fire |
| `wc.order.submitted` | `woocommerce_checkout_order_processed` + `woocommerce_store_api_checkout_order_processed` | Classic and block checkout; not a paid event; ignore draft orders; dedupe per order for this trigger |
| `wc.order.status_changed` | `woocommerce_order_status_changed` | Actual old/new transition; allow optional from/to selectors; repeated real transitions permitted |
| `wc.order.paid` | `woocommerce_payment_complete` | Payment completion hook; do not equate all processing statuses with payment; document gateways that bypass hook |
| `wc.order.completed` | derive from status transition adapter | Transition into completed; not necessarily shipment |
| `wc.order.cancelled` | derive from status transition adapter | Transition into cancelled |

Do not label checkout submission as universal `order.created`. Admin-created, imported and REST-created orders may not go through checkout hooks; use status transition flow where appropriate. Add a separate all-channel order-created trigger only after testing persisted, populated orders across those channels. Do not dispatch for `checkout-draft`. Derive specialized status events from the same adapter; flows matching multiple distinct trigger types are intentionally independent. Verify hook signatures and argument counts against the supported Woo versions. Use event context for old/new status; do not infer from a later lookup. Do not use a permanent order+status pair dedupe key for status changes because the same transition may legitimately occur again.

### 6.2 Field catalogs (initial minimum)

| Provider | Field IDs (examples and required baseline) |
|---|---|
| event | `event.id`, `event.type`, `event.occurred_at`, `event.old_status`, `event.new_status` (last two only when available) |
| site | `site.name`, `site.url`, `site.timezone`, `site.locale` |
| post | `post.id`, `post.type`, `post.title`, `post.slug`, `post.status`, `post.permalink`, `post.excerpt`, `post.author_id`, `post.published_at` |
| user | `user.id`, `user.display_name`, `user.first_name`, `user.last_name`, `user.email`, `user.roles`, `user.registered_at` |
| comment | `comment.id`, `comment.post_id`, `comment.author_name`, `comment.content`, `comment.date`, `comment.status` |
| order | `order.id`, `order.number`, `order.status`, `order.currency`, `order.total`, `order.subtotal`, `order.discount_total`, `order.shipping_total`, `order.tax_total`, `order.payment_method`, `order.payment_method_title`, `order.created_at`, `order.paid_at`, `order.customer_id`, `order.items`, `order.coupons` |
| billing | `order.billing.first_name`, `last_name`, `full_name`, `phone`, `email`, `address_1`, `address_2`, `city`, `state`, `postcode`, `country` (all prefixed `order.billing.`) |
| shipping | Corresponding permitted address fields under `order.shipping.`; nullable where absent |
| order item schema | `id`, `product_id`, `variation_id`, `name`, `quantity`, `sku` (nullable), `subtotal`, `total`, `tax`; money strings; quantity type explicitly supported by WC getter |

Use order line item stored name/quantity/totals (transaction facts), not current product name/price. Current SKU/category lookup is related live data and may be missing for deleted products; make this clear in field docs. Guests may have customer_id 0; do not infer a user. Customer lifetime spend, previous orders, product categories and custom fields are later unless required for the first pilot. Never expose passwords, session tokens, payment credentials, `_`-prefixed protected metadata or arbitrary options. For later metadata support require explicitly allowed keys and capability checks; default deny.

### 6.3 Reference syntax and resolution

Canonical reference strings are catalog field IDs, e.g. `order.billing.phone`. In collection scopes use `item.name`, `item.quantity` and `index` (zero-based) only within a map or filter. `root` fields remain accessible from inside iteration. No arbitrary method calls, bracket expressions, dynamic key execution or access to globals. Field references are resolved by provider registry, not PHP object property introspection. Typed field picker filters by trigger and scope. Missing field vs explicit null is preserved.

Capture planner statically walks conditions, payload, transform arguments and iterator bodies, collecting referenced root fields. Resolve lazily within an event-wide memoized context, reuse data across matched flows and avoid N+1 item lookups. Root fields are captured synchronously before transport and discarded after preparation. Enforce size/depth/time limits and produce safe error codes rather than partial/truncated financial data. Conditions evaluated first can avoid unnecessary payload resolution. No live record lookup on retry/replay of a frozen request.

## 7. Flow configuration and typed payload AST

Store a versioned JSON definition. Publish validates the entire definition against the current registry and a strict structural schema. A draft can be incomplete but must satisfy size/safety limits. The active revision is immutable; editing creates a draft. Enabled/paused/deleted state is separate from draft/published state. New flows default disabled; publish and enable are separate explicit actions. Use optimistic locking (`lock_version`) for concurrent edits; reject stale writes with HTTP 409.

### 7.1 Canonical example (complete order flow)

```json
{
  "schema_version": 1,
  "trigger": {"id":"wc.order.submitted","options":{}},
  "conditions": {"kind":"group","mode":"all","children":[
    {"kind":"rule","left":{"kind":"field","ref":"order.status"},"operator":"not_equals","right":{"kind":"literal","value":"checkout-draft"}}
  ]},
  "payload": {"kind":"object","entries":[
    {"key":"order_number","value":{"kind":"field","ref":"order.number"}},
    {"key":"customer_name","value":{"kind":"field","ref":"order.billing.full_name","transforms":[{"id":"text.trim","options":{}},{"id":"text.default","options":{"value":"Customer"}}]}},
    {"key":"phone","value":{"kind":"field","ref":"order.billing.phone","transforms":[{"id":"phone.normalize","options":{"region":"IN","format":"E164"}}]}},
    {"key":"total","value":{"kind":"field","ref":"order.total"}},
    {"key":"currency","value":{"kind":"field","ref":"order.currency"}},
    {"key":"items","value":{"kind":"map","source":{"kind":"field","ref":"order.items"},"body":{"kind":"object","entries":[
      {"key":"name","value":{"kind":"field","ref":"item.name"}},
      {"key":"qty","value":{"kind":"field","ref":"item.quantity"}}
    ]}}},
    {"key":"product_summary","value":{"kind":"map","source":{"kind":"field","ref":"order.items"},"body":{"kind":"template","template":"{{item.name}} × {{item.quantity}}"},"transforms":[{"id":"collection.join","options":{"separator":"\n"}}]}}
  ]},
  "destination": {
    "url":"https://example.com/webhook",
    "method":"POST","body_format":"json","headers":[],"query":[],
    "authentication":{"type":"none"},"timeout_seconds":15
  },
  "delivery": {"max_attempts":5,"retry_mode":"safe_only","missing_value_policy":"error"}
}
```

The endpoint is deliberately fictional. The exported definition must contain no secrets; credential IDs become unresolved aliases requiring mapping on import. `order.total` is a decimal string by design, not a JSON number. A destination requiring minor units can use explicit exact conversion. Preview and live execution use the same backend compiler.

### 7.2 Node types and semantics

| kind | Required members | Output |
|---|---|---|
| `literal` | `value` (valid JSON) | Exact type/value; never interpolate |
| `field` | `ref` | Typed resolver result |
| `template` | `template` | String interpolation of `{{field.id}}`; scalar only; no eval/conditionals/loops |
| `object` | `entries` ordered `{key,value}` | JSON object, including `{}` when empty; duplicate keys rejected |
| `array` | `items` list of nodes | JSON array, including `[]` |
| `map` | `source`, `body` | Evaluate body once for each source list element; scoped `item` and `index` |
| `filter` | `source`, `condition` | Preserve matching source items and ordering; scoped condition |

Any node may carry ordered `transforms` (array of `{id,options}`); transform registry validates types and options. `on_missing` optional per node: `error` (default), `null`, `omit` (object entry only), `default` with `default_value`. A missing-aware default transform may resolve missing before missing policy applies. No silent casts; explicit null is allowed unless validation/transform requires a value. Array omission not supported; do not shift indexes accidentally. Empty list is valid. Duplicate keys, reserved pollution keys `__proto__`, `constructor`, `prototype`, invalid references, unknown IDs and incompatible transform sequences rejected. Preserve false, zero, empty values. JSON literal objects/arrays parsed with explicit object vs array representation.

Template grammar: `{{` + registered ref + `}}`; escaped literal braces supported by a documented `\\{{` sequence; reject malformed/unclosed tokens. Missing references follow policy, never leave unresolved token text. String interpolation accepts scalar values only (bool -> `true`/`false`, decimals as strings); objects/lists require explicit stringify or join. Build structured JSON from typed nodes and `wp_json_encode`/strict error handling; never interpolate unescaped text into a raw JSON string. Optional advanced JSON editor is an AST JSON representation or parse a restricted JSON template into typed nodes; it must not create a second divergent execution engine.

Default caps: 256 KiB flow config; 256 nodes total; depth 12; 12 transforms/node; 500 list elements per map/filter; max 5,000 evaluation operations; 512 KiB encoded body; max 64 headers, 64 query parameters, 2 KiB per header, 2 KiB static URL. Enforce server-side with typed limit errors. Nested iteration shares total operation budget. Caps are proposed and may be revised based on performance measurements.

## 8. Transformer system

Every transformer definition includes ID, label, description, category, accepted types, output type(s), option JSON schema, example inputs/outputs, implementation version and whether it can accept missing/null. Options are validated on publish and at execution. Deterministic results given input and context; no filesystem, DB, network or arbitrary code. All errors identify field/node/transform index and stable error code without leaking values.

| MVP transformer ID | Input -> output | Options and behavior |
|---|---|---|
| `text.trim` | string -> string | Unicode-safe trim |
| `text.upper`, `text.lower`, `text.title` | string -> string | Unicode casing, locale limitations documented |
| `text.replace` | string -> string | literal search/replace; no regex MVP |
| `text.strip_html` | string -> string | plain text, decode only as documented |
| `text.truncate` | string -> string | max characters, optional suffix |
| `text.split` | string -> array | nonempty delimiter, bounded output |
| `text.default` | any/missing -> same or option type | default for missing/null/optional empty string, not false/0 |
| `value.map` | scalar -> scalar | explicit typed mapping pairs, unmatched policy |
| `type.string`, `type.integer`, `type.decimal`, `type.boolean` | scalar -> target | strict parse, no PHP truthiness; reject invalid/overflow |
| `number.round` | decimal -> decimal | scale and rounding mode (half-up default) |
| `number.multiply`, `number.divide` | decimal/integer -> decimal | exact arithmetic, explicit scale, reject division by zero |
| `number.minor_units` | decimal -> integer | currency scale required or validated currency lookup, overflow errors |
| `number.format` | decimal/integer -> string | explicit decimals, separators; presentation only |
| `currency.format` | decimal -> string | explicit currency code/locale or reference to currency; no FX conversion |
| `date.format` | datetime -> string | format, IANA timezone; invalid values rejected |
| `date.timestamp` | datetime -> integer | seconds, not milliseconds |
| `date.add` | datetime -> datetime | bounded duration and timezone semantics; test DST |
| `phone.normalize` | string -> string | region required for national numbers; E.164 or digits-only; use maintained libphonenumber port; invalid -> error |
| `collection.join` | array of scalars -> string | separator; no implicit nested stringify |
| `collection.count` | array -> integer | distinct line count, not quantity sum |
| `collection.sum` | array of numeric values -> decimal | exact; map item quantities first |
| `collection.first`, `collection.last` | array -> any | empty returns missing |
| `collection.unique` | array -> array | strict typed equality, stable order |
| `json.stringify` | any serializable -> string | JSON encode with limits |
| `url.encode` | string -> string | RFC3986 encode; query serializer handles its own encoding |

Use `template` for concatenation; use `map`/`filter` AST nodes for collection iteration rather than inventing a second nested transformation syntax. Advanced grouping, user-defined profiles, regex, address formatting, state/country lookup and calculated values referencing several root fields are post-MVP. Explicit dynamic option references MAY be supported in v1 via `{ "kind":"field", "ref":"..." }` for options declared as reference-capable (e.g. currency code); all others literal only. Resolve and type-check through same capture planner. If this extension is not shipped, keep options literal and expose fixed currency formatting. Do not implement half-supported UI options.

## 9. Condition engine

Condition group `{kind:"group",mode:"all"|"any",children:[...]}` supports nesting and short-circuit evaluation. Rule `{kind:"rule",left:ValueNode,operator:string,right?:ValueNode}`. Limit group nesting 5 and rules 50. No empty groups in saved published flows; use `conditions:null` to represent unconditional. Empty draft groups allowed. Rule nodes share resolver, transforms and scope rules; prohibit map/filter inside rule operand in MVP except bounded field-derived collection operations. Operators: `equals`, `not_equals`, `gt`, `gte`, `lt`, `lte`, `contains`, `starts_with`, `ends_with`, `in`, `not_in`, `exists`, `is_null`, `is_empty`, `is_true`, `is_false`. Type-strict equality with decimal numeric comparison where explicit; no lexicographic numeric ordering or PHP loose comparisons. `exists` is false only for missing. `is_empty` applies to empty string/list/object (not zero or false). Missing value in comparisons yields false including negated comparison; incompatible operand types or invalid options are errors. `not_equals` never treats missing as unequal. Dry-run shows evaluated branches, short-circuited nodes and outcome with redacted values.

## 10. HTTP request planner and transport

- Destination URL is static, user configured, HTTPS by default (public HTTP not supported in MVP). No credentials in URL userinfo; query values may be literal or typed scalar nodes. Reject fragments, invalid schemes and dynamic hosts; retain user-supplied webhook path confidentially. Existing URL query parameters allowed, no duplicate key ambiguity; append structured query using RFC3986 encoding exactly once.
- Methods POST, PUT, PATCH, DELETE and GET. GET uses query only; DELETE body only if explicitly configured. JSON, `application/x-www-form-urlencoded` (flat scalar object only; nested input rejected), `text/plain` (string only), `none` (no body). Set content type based on serializer, accept custom content type only on text if validated. Encode exact bytes once, persist bytes, send identical bytes on retry. Do not set `Content-Length`, `Host`, `Connection`, `Transfer-Encoding` or other hop-by-hop headers manually. Reject CR/LF and invalid names; header names case-insensitive, reject duplicate/auth collisions. Dynamic header values not in MVP; use credential references.
- Credential types: none, Bearer, Basic, API key in named header; query key auth deferred to avoid leakage. Secrets stored only via vault. Authentication attached at send time; frozen record references credential ID, no auth header values in body or logs. A rotated credential is intentionally used for queued retries. Credential deleted/revoked -> blocked. Forbid changing credential type/name in place if incompatible with queued plans; create new credential.
- Use `wp_safe_remote_request` with `sslverify=true`, `redirection=0`, `reject_unsafe_urls=true`, bounded timeout (default 15s, max 30s), `limit_response_size` (e.g. 64 KiB). Validate URL on save, test and immediately before send. Disable redirect following, even to same host, to prevent leaking auth. Block loopback, private/link-local, multicast, reserved ranges and internal/metadata hostnames/IPs, including IPv6 and all DNS A/AAAA answers; no user bypass in MVP. WordPress safe API is defense-in-depth, not a complete DNS-rebinding guarantee; enforce network egress restrictions in production and document residual risks. Fail closed if hostname validation cannot be completed safely. Do not implement a homegrown socket transport. Verify WordPress safe request restrictions and test DNS policy under supported hosting. Only authorized admins configure endpoints.
- Inject `X-Webhook-Craft-Delivery-Id` and event ID as non-secret identifiers; optional configured `Idempotency-Key` header only when destination contract supports it. Stable key across attempts of same delivery; explicit replay-new creates new key. No claim that arbitrary recipients honor idempotency.
- Response classification: 2xx delivered (HTTP accepted, not business completion); 3xx terminal redirect blocked; 400/401/403/404/405/410/413/415/422 terminal; 409 terminal unless destination explicitly defines otherwise; 408/429/5xx potentially retryable subject to method/idempotency policy; DNS/connect failure only safe to retry when transport proves no request sent. Timeout or ambiguous connection reset -> outcome unknown; no automatic retry in safe-only mode unless receiver idempotency is configured. Generic WP_Error often cannot prove send phase; conservatively classify unknown. Retry-After seconds/date supported for eligible errors, bounded to max interval. Malformed responses are unknown. Response body may be truncated; do not parse business success unless a later explicit response policy exists.

## 11. Persistence and queue reliability

Use custom per-site tables via `$wpdb->prefix . 'webhook_craft_*'`, `dbDelta` for compatible changes and explicit ordered migrations for data/index changes. Use InnoDB, charset/collation from WordPress. IDs BIGINT UNSIGNED; UTC DATETIME; JSON stored as LONGTEXT with explicit schema validation for broad host compatibility. All SQL prepared; allowlisted identifiers and sort fields. Do not assume foreign keys or database JSON operators. Never query delivery bodies for list UI. Below is logical schema (implementation must include migration tests).

| Table | Columns (not exhaustive types; `?` nullable) | Indexes / constraints |
|---|---|---|
| `flows` | id, uuid CHAR(36), name VARCHAR(191), enabled TINYINT, active_revision_id?, draft_cipher LONGTEXT, lock_version INT, created_by, updated_by, created_at, updated_at, deleted_at? | PK id; UNIQUE uuid; enabled/deleted_at |
| `flow_revisions` | id, flow_id, revision_no INT, trigger_id VARCHAR(100), schema_version, definition_cipher LONGTEXT, checksum CHAR(64), created_by, created_at | PK id; UNIQUE(flow_id,revision_no); trigger_id,flow_id |
| `deliveries` | id, uuid, flow_id, revision_id, event_uuid, trigger_id, source_type?, source_id?, data_subject_ref?, is_test TINYINT, dedupe_hash CHAR(64), parent_delivery_id?, replay_mode?, status VARCHAR(32), request_cipher?, credential_id?, idempotency_key CHAR(64), retry_mode, attempt_count, max_attempts, next_attempt_at?, lease_token?, lease_until?, last_http_status?, last_error_code?, created_at, updated_at, terminal_at?, expires_at? | PK id; UNIQUE uuid; UNIQUE dedupe_hash; (status,next_attempt_at); (status,lease_until); (flow_id,created_at,id); (terminal_at,id); subject/source lookup |
| `attempts` | id, delivery_id, attempt_no, started_at, finished_at?, outcome, http_status?, duration_ms?, error_code?, safe_message?, response_excerpt_cipher? | PK id; UNIQUE(delivery_id,attempt_no); started_at |
| `credentials` | id, uuid, name, type, public_config_json, secret_cipher, key_version, created_at, updated_at, revoked_at? | PK id; UNIQUE uuid |

Protect draft data too: `draft_cipher` stores encrypted serialized draft under the same vault mechanism. URLs often contain secret paths; encrypt definitions and request plans, not only auth credentials. Checksums derived from canonical content (do not expose externally). Source IDs and subject references are personal data; store only minimum necessary, use keyed HMAC for email-based guest identifiers, do not store plaintext email in indexes. Keep event UUID and dedupe hashes even if request data erased until bounded retention expires. Separate minimal preparation failure or skipped status; no HTTP attempt for either. Default log mode records preparation failures, optionally skips (off by default).

### 11.1 Delivery state machine

```mermaid
stateDiagram-v2
    [*] --> queued: persist plan
    [*] --> preparation_failed: invalid or missing data
    [*] --> skipped: conditions false (optional)
    queued --> sending: atomic claim
    retry_wait --> sending: due and claimed
    queued --> cancelled: pause/delete/cancel
    retry_wait --> cancelled: pause/delete/cancel
    sending --> delivered: HTTP 2xx
    sending --> retry_wait: safe retryable failure
    sending --> failed: terminal/exhausted
    sending --> unknown: ambiguous result or expired lease
    sending --> blocked: security/credentials revoked
    unknown --> retry_wait: only explicit safe idempotent policy / admin action
```

`delivered`, `failed`, `unknown`, `blocked`, `cancelled`, `preparation_failed`, `skipped` are terminal for normal scheduler processing. Replay creates a linked delivery row; original history unchanged. Explicit unknown -> retry transition only if policy permits and admin/worker audit records decision; prefer new linked row for manual action. `sending` cannot be cancelled once network call has started; UI states pause may not stop in-flight request.

### 11.2 Durable outbox algorithm

1. Trigger adapter creates event and dispatches only enabled matching published flows; cache index per request. Determine stable dedupe hash of site, flow ID and adapter event identity. For checkout-submitted use stable per-order identity; for other hooks default event UUID unless genuine occurrence ID available. Deduping is per flow, not across distinct flows. Dedupe retention is bounded; never promise permanent exactly-once. Concurrent same checkout dedupes through database unique index.
2. Resolve data and conditions; compile and validate frozen request. Catch typed exceptions at per-flow boundary so one failing flow never prevents another or aborts originating WordPress action. Persist queued delivery first using unique dedupe constraint; on duplicate, reuse existing row/no second send. No HTTP on source path. If persistence fails, emit safe health/error diagnostic; source event may be lost (no cross-plugin transaction).
3. Enqueue scheduler action with numeric delivery ID only, group `webhook_craft`; if scheduling fails, queued row remains recoverable. Use Action Scheduler APIs after initialization; defer enqueue if hook fires earlier. Never serialize payload, credentials, URL or PII into scheduled action args.
4. Worker loads row, verifies flow still enabled, site execution allowed and credentials valid; atomically claim due row with single conditional UPDATE by id/status/due time, unique lease token, attempt_count increment and lease_until (e.g. 120s > max request timeout + overhead). Use transaction for claim plus attempt-start insertion, commit before network. Only one claim wins. Do not hold DB transaction during HTTP. Use lease token as fencing for final updates. Re-check enabled and policy immediately before send. Pause cancels queued/retry rows; a race with in-flight requests is documented.
5. Transport validates URL, fetches current credential, dispatches frozen bytes. Persist attempt outcome and delivery state in short transaction conditioned on lease token. On stale token, do not overwrite newer outcome; log safe health event. Retry due time persisted before scheduling next action. Attempt count includes initial try; max default 5, allowed 1–8. Backoff e.g. 60s, 300s, 900s, 3600s with jitter, bounded Retry-After up to 24h. If attempts exhausted classify failed or unknown according to last result.
6. Watchdog runs every 5 minutes: scan bounded batches of due queued/retry rows, schedule missing jobs (duplicates harmless via atomic claim), detect expired sending leases and mark unknown unless explicit receiver-idempotent retry policy allows rescheduling; do not blindly resend after process death. Use periodic reconciliation plus site health status. Ensure watchdog scheduled on scheduler init and repair if missing; real cron recommended for low-traffic sites. No shared global scheduler tables manipulation.
7. Retention prunes terminal deliveries/attempts in batches, never active rows. Delete attempt records and terminal row transactionally where possible. Keep active work capped (e.g. 7 days max pending/retry, then terminal). Defaults: request replay data and history 30 days, optional response excerpts off, retention configurable 1–90 days. Dedupe may be lost after purge; disclose. Disable/delete cancels unsent work, never resumes automatically; operator can replay explicitly. Global pause (staging/maintenance) blocks transport; preserve queued work only if explicitly configured, default require review before resuming.

### 11.3 Delivery guarantees and retry policy

Repeated delivery attempts are possible; neither at-least-once successful delivery nor exactly-once external side effects can be guaranteed. Crash after HTTP accepted but before local commit yields unknown. Two modes: `safe_only` default (retry only when no send was proven, or receiver-idempotency explicitly confirmed; 429/5xx may still have side effects unless receiver contract says safe), `at_least_once` explicit opt-in (may repeat external actions; retry 408/429/5xx and transient ambiguous transport failures). Option `receiver_idempotency` config names header and records user assertion; no inference from method alone. Explicitly warn on POST replay. Unknown outcomes must show no automatic resend unless policy allows. Manual replay: frozen request by default, linked parent, choose preserve key (retry same logical delivery) or new key (new logical action), default preserve when supported; confirmation for duplication risk. Rebuild from current data is separate future action, not called replay. Authentication rotation applies on replay; original method/URL/body preserved. Never replay if request erased, flow disabled/deleted, destination policy fails or credential revoked.

## 12. Security, privacy and operational safety

| Concern | Required implementation |
|---|---|
| Admin authorization | Custom caps `webhook_craft_manage_flows`, `webhook_craft_manage_credentials`, `webhook_craft_view_logs`, `webhook_craft_send_tests`, `webhook_craft_replay`, `webhook_craft_manage_settings`, `webhook_craft_view_sensitive`; default administrators only; object/site checks on every REST endpoint |
| CSRF | WordPress REST cookie nonce (`X-WP-Nonce`), permission callbacks; nonce never substitutes for capability |
| XSS / SQL injection | Strict DTO validation, prepared SQL, escape rendered output, no `dangerouslySetInnerHTML` with user data, safe JSON encoding, CSV injection guard if export later |
| Secrets at rest | Authenticated encryption via libsodium secretbox or vetted AEAD; random nonce per record, key version, context binding (AEAD AAD or encrypted context verified on decrypt); key stored outside DB via deployment config/constant, not returned to browser; fail closed if unavailable; documented rotation/re-encryption and backup recovery |
| Provisioning | Installer checks crypto support; recommend `WEBHOOK_CRAFT_MASTER_KEY` from environment/wp-config, 32 random bytes base64; never silently create key alongside ciphertext in DB. Require explicit external master key in MVP; no salts fallback shipped. Provide clear setup instructions and a health screen; no live flow activation before key is configured |
| UI disclosure | Credentials write-only; destination URL masked in lists, full URL only for authorized editor; request/response details redacted by default, reveal explicit and cap-gated; never display auth headers |
| Privacy | Default no raw full source snapshots or response bodies. Frozen payload encrypted, retention bounded. Integrate WP personal data exporter/eraser; map registered user or keyed normalized billing email to delivery; erase bodies and any identifiable indexes/metadata, cancel pending sends for erased data, retain minimal nonidentifying metrics where legally appropriate. Cannot recall external deliveries; document site owner responsibility |
| Staging/cloning | Persist origin site identity and detect URL/environment changes; default disable outbound execution on non-production (`wp_get_environment_type`) and on origin mismatch; explicit admin acknowledgement to resume. Test send still external and separately gated |
| Limits | Bound body/response/options/list size, max queue batch, request timeout, evaluation budget; no arbitrary regex/eval. Per-flow and global concurrency limits optional after MVP; default worker batch small and documented |
| Failure handling | Typed safe errors; no raw exception stack, request URL, token or PII in PHP logs, Action Scheduler logs, analytics or REST list responses |

Never send a request merely because user previews data, saves/publishes a configuration or imports a template. Test delivery is a real request, explicit confirmation with masked destination and chosen sample. Prefer synthetic fixture by default; real order sample requires authorized user and clear PII warning. Tests tracked separately with `is_test` flag and never satisfy live dedupe; test execution uses same transport/policy, default one attempt. Default preview redacts sensitive fields and transformation intermediate results unless capability and explicit reveal; no preview cache persisted by default. No mandatory external services, telemetry or unsolicited data transfer.

## 13. REST API specification

Prefix `/wp-json/webhook-craft/v1`. Every route has explicit `permission_callback`, request argument schema plus domain validation. List endpoints use `page`, `per_page` (default 20, max 100), allowlisted sort/status filters; response includes total/page metadata. Return safe `WP_Error` codes with HTTP statuses; structured field errors `{path,code,message}`. 400 malformed, 401 unauthenticated, 403 unauthorized, 404 absent, 409 stale revision or invalid state, 422 invalid definition, 429 rate limit, 503 unavailable infrastructure. Never expose decrypted secrets. REST must not call synchronous HTTP from preview or save.

| Method and path | Behavior | Capability (suffix of webhook_craft_) |
|---|---|---|
| GET `/catalog` | Trigger/field/transform/operator definitions, availability, schema versions | manage_flows |
| GET/POST `/flows` | Paginated summary / create disabled draft | manage_flows |
| GET/PATCH `/flows/{id}` | Draft + active revision summary / update with lock_version | manage_flows |
| POST `/flows/{id}/publish` | Validate and publish immutable revision; not enable automatically | manage_flows |
| POST `/flows/{id}/enable`, `/disable` | Toggle; disable cancels queued work | manage_flows |
| DELETE `/flows/{id}` | Soft delete and cancel pending, preserve history | manage_flows |
| GET `/flows/{id}/revisions` | Version summaries (restore by creating draft later) | manage_flows |
| GET `/samples?trigger=...&search=...` | Limited authorized source records or fixture IDs, no PII list by default | manage_flows + source read permissions |
| POST `/preview` | Compile draft/definition against sample; condition trace, masked request and errors; no persist/send | manage_flows + source read permissions |
| POST `/test-deliveries` | Explicit request confirmation, queue test and return 202 ID | send_tests + manage_flows + source read permissions |
| GET `/deliveries`, `/deliveries/{id}` | Summary and redacted detail, attempts | view_logs |
| POST `/deliveries/{id}/reveal` | Authorized sensitive preview, no secrets; audit safe action | view_logs + view_sensitive |
| POST `/deliveries/{id}/replay`, `/cancel` | Linked delivery / cancel pending; replay risk confirmation | replay |
| GET/POST `/credentials` | Masked summaries / create write-only secret | manage_credentials |
| PATCH/DELETE `/credentials/{id}` | Rotate secret / revoke (block affected pending) | manage_credentials |
| GET/PATCH `/settings` | Retention, global pause, environment acknowledgement | manage_settings |
| GET `/health` | Queue, migration, encryption and integration availability | manage_settings |

Draft preview request includes either flow ID + lock_version or unsaved definition, sample reference and reveal flag; validate with same server services. Return `{matched, payload, request:{method,url_masked,headers_redacted,body_format}, trace, warnings, errors}`; trace excludes raw PII by default. Server must enforce source access (e.g. `current_user_can('read_post', $id)` and appropriate Woo order permissions) and no arbitrary record IDs for other sites. Every modifying request checks caps and nonce. Credentials referenced in flows validated for availability and caller authority; only credential managers can create/rotate. MVP restricts all these caps to admins; if delegating later define credential-use permission independently.

## 14. Admin application and UX specification

Menu: **Webhook Craft** → Flows, Delivery History, Credentials, Settings, System Health. Dashboard may be a summary on Flows page; no separate dashboard needed for MVP. All pages support empty/loading/error states, pagination, confirmation dialogs, keyboard access and responsive layouts. Do not render secrets in HTML boot data. Store only unsaved form state in React state or registered `@wordpress/data` stores, not persistent localStorage (contains potentially sensitive endpoint paths). Warn on unsaved navigation. Server is source of truth; local validation is advisory.

### 14.1 Flows list

Columns: name, trigger label, masked destination host, active/draft state, enabled status, recent success/failure counts (bounded query), last delivery time. Actions: create, edit, duplicate as disabled draft, enable/disable, delete with confirmation. Duplicate never copies credential secrets; references can remain only if user authorized. Search by name and filter by trigger/enabled. Missing integration shows warning with disable/fix actions. Show a notice if global pause or environment restriction prevents sending. Do not silently discard draft on publish failure.

### 14.2 Flow editor

Single page with persistent header (name, status, unsaved flag, Save draft, Publish, Enable/Disable). Five tabs (Trigger, Conditions, Payload, Destination, Delivery), plus persistent Preview/Test drawer, no canvas:

| Section | Controls and behavior |
|---|---|
| Trigger | Integration and trigger picker, contextual description, trigger options (post type, status transition filters), available data catalog preview |
| Conditions | Nested all/any groups; add rule; left field or literal; compatible operators/right field or literal; test result and explanation |
| Payload | Recursive object/array editor; key input; literal/dynamic/template/map/filter modes; draggable reorder with keyboard equivalents; typed static values; searchable grouped field picker; scoped collection fields |
| Destination | URL, HTTP method, format, query entries, headers, credential selector |
| Delivery | Timeout, retry policy, attempt limit, idempotency support warning |
| Preview & test | Synthetic sample or authorized real record, dry-run request preview, validation errors, field/transform trace, Copy JSON (subject to permissions), separate confirmed Send Test action |

Payload row must show source type and output type. Transform chain editor: Add converter, option fields generated from registry schema, drag/reorder, remove, invalid sequence indication, intermediate values on preview. Each node has stable client UUID for UI identity (not semantic server field); remove UI-only keys before serialization. Root payload may be any JSON type; form format requires object, text requires string, GET requires no body. `map` opens a nested editor exposing `item` and `index`. `filter` opens scoped condition group. Keep simple key/value builder as default view, nested options progressive disclosure. Do not require writing JSON. Provide advanced AST JSON view as read-only + validated paste/import only if it fits MVP; do not create a second syntax.

Preview is explicit action or debounced after sample selection, with cancel/stale-response guard; do not call on every keystroke without limit. Show original, transformed and serialized representations; avoid misleading raw money type conversion. Draft saved separately from active revision. Enabling a flow with unpublished changes uses last published revision and must warn. Publishing a changed endpoint affects future events only; existing frozen deliveries retain original URL. Provide option to cancel pending old-revision deliveries explicitly, not silently redirect them.

### 14.3 Delivery history

Summary counts (queued, retrying, sent, failed/unknown, blocked), filters (flow, status, date, event/test), paginated table (ID, time, trigger, source safe label, attempt count, status, HTTP code). Detail timeline with attempt start/end/duration, safe errors, retry due time, revision, masked URL, redacted body and optional response excerpt. `delivered` label should say HTTP accepted; no guarantee message delivered to end user. Unknown state explains ambiguity; replay confirmation mentions duplication. If retention or erasure removed the payload, mark non-replayable. No sensitive values in searchable list columns. Distinguish test vs live records clearly. Bulk replay not MVP (high duplication risk).

### 14.4 Credentials and settings

Credential list name/type/last updated/active reference count only; write-only secret field, rotate and revoke. No display or export secret. Vault health check, documentation to configure key. Settings: log retention, optional response excerpt storage (off), optional skip logs (off), global pause, environment safety, uninstall deletion opt-in. Health: WordPress/Woo compatibility, scheduler ready, pending count/oldest job, failed migrations, encryption status, last watchdog run, cron advice, safe diagnostic export (no URLs/PII/secrets). Support docs link; no remote telemetry.

### 14.5 Frontend structure and state

`types/` mirrors versioned API DTO/AST discriminated unions. `api/client.ts` handles nonce, typed response/error, abort controllers. Stores: `catalog`, `flowEditor`, `deliveries`, `credentials`, `settings`; keep component-local transient UI state where possible. `PayloadNodeEditor.tsx` recursive renderer with explicit scope prop, `FieldPicker.tsx`, `TransformChain.tsx`, `ConditionGroup.tsx`, `DestinationEditor.tsx`, `PreviewPanel.tsx`. Use no generic mutable global event bus. For complex validation use shared generated JSON Schema for structure and server-authoritative business validation. React never executes interpolated user expressions. REST routes rather than direct admin AJAX.

### 14.6 Trigger-first experience

List rows show flow name, source, human-readable event and options, enabled state, last delivery. The editor summary is generated from current configuration: WHEN (event and trigger-specific options), IF (conditions), PREPARE (fields and transformations), SEND TO (masked destination), ON FAILURE (policy). A trigger source selector displays only registered and available integrations for new flows; a previously configured unavailable trigger remains visible with repair guidance. Trigger options are schema-driven, including actual available post types and Woo statuses, and validate on server. Switching trigger warns if referenced fields become invalid, retains the draft for repair, and never silently drops mappings. Do not offer custom hooks, scheduler or manual execution as generic MVP events; see product spec for later scope. Manual test delivery is not a trigger. Single trigger per flow; separate flows can subscribe to one event. See `docs/UI_UX.md` for detailed screen requirements.

## 15. Schema migrations, lifecycle and operational commands

Activation creates/updates tables, grants custom capabilities to administrators, records installation identity and encryption readiness. No sample flows auto-enabled. Migrations guarded by lock; versioned option `webhook_craft_db_version` updated only after success; incremental and repeatable; avoid long destructive migrations during normal request. On schema incompatible/error, plugin remains admin-readable health screen and fails closed for delivery. Do not automatically resend old work after plugin reactivation or site clone; require resume acknowledgement if pending work remains.

Deactivation stops plugin dispatch and only its own scheduled actions/watchdog; preserves data and records active deliveries unknown if their lease expires on next activation. Do not delete shared Action Scheduler storage. Uninstall preserves data unless explicit user setting enabled; if enabled remove own tables/options/caps/jobs across supported activation scope; never remove other plugins' scheduler records. Document how to purge manually if uninstall preserves data.

Optional WP-CLI for MVP operations once core complete: `wp webhook-craft health`, `wp webhook-craft reconcile --limit=100`, `wp webhook-craft prune --dry-run`, `wp webhook-craft pause`, `wp webhook-craft resume --confirm`. Respect site context, global pause and same security policy; never print secrets or payload by default. CLI does not bypass confirmation for sending/replay. Add operational docs for real cron and monitoring queue age on low-traffic stores. If Action Scheduler unavailable, capture/persist can continue only if storage and encryption healthy, but UI reports no delivery until scheduler restored; no sync fallback.

## 16. Example end-to-end flows and expected outputs

All endpoints below use fictional `example.com`; never call them from automated tests. Use transport fakes and locally controlled integration test harnesses with explicit test-only policy injection (no production bypass).

### A. WooCommerce → automation platform (reference flow)

Input sample: checkout submission order 1042, `ramesh sharma`, national phone `9876543210`, currency INR, total decimal `849.00`, two Ker Sangri Pickle and one Lahsun Chutney. Configure order number, full name, normalized E.164 phone, order total/currency, map item names/quantities and formatted summary. Optionally add title case converter. Expected JSON with exact types:

```json
{
  "order_number": "1042",
  "customer_name": "ramesh sharma",
  "phone": "+919876543210",
  "total": "849.00",
  "currency": "INR",
  "items": [
    {"name":"Ker Sangri Pickle","qty":2},
    {"name":"Lahsun Chutney","qty":1}
  ],
  "product_summary":"Ker Sangri Pickle × 2\nLahsun Chutney × 1"
}
```

Phone validation must use proper region support, not blindly add +91. `order.number` is a string (custom order numbers may contain prefixes). Order submitted is not paid. For prepaid payment confirmation select paid trigger; for COD confirmation use submission/status and payment method condition. Avoid duplicate notifications across distinct triggers by configuring only intended flow. Verify actual Pabbly workflow and provider field schema during deployment.

### B. WordPress post published → external content index

Trigger `wp.post.published`, post type `post`; condition post status `publish`; payload `{ "event":"post_published", "id":123, "title":"New article", "url":"https://example.com/new-article", "published_at":"2026-12-16T06:00:00Z" }`; POST JSON, Bearer credential. Works without WooCommerce installed. Autosave and revision do not send; update of already published post does not fire published trigger. Republish after draft is a new event by design.

### C. WordPress new user → CRM

Trigger `wp.user.registered`; payload user ID, display name, email and registered date; only explicitly chosen fields sent. A newly registered user's first/last meta may be missing at hook time; configure missing policy or use display name. Do not send roles/password unless role explicitly selected and no password fields available at all. Ensure site owner has appropriate legal basis for data transfer.

### D. Conditional COD order → external verification service

Trigger `wc.order.submitted`; condition `order.payment_method == "cod" AND order.total >= decimal("500.00")` represented using a literal string plus explicit `type.decimal` transform for typed decimal comparison; otherwise no delivery. Use exact decimal arithmetic. Customer order count condition is later enrichment, not MVP. Verify endpoint authorization and duplicate behavior.

### E. Direct Chatflow template API

Use generic destination URL/method/header auth and nested payload built from the real Chatflow API documentation. Use approved template identifiers, variable order, phone format and provider policy. Do not hardcode Pabbly-specific behavior in core. No assertion that API sends succeed until tested against the actual account. If provider requires dynamic request signature, OAuth or response parsing not supported in MVP, continue using Pabbly Connect until extension is built.

## 17. Testing and acceptance matrix

### 17.1 Unit tests (pure core)

- Field resolver: memoization, scope errors, missing/null/false/0, empty object vs array, Unicode strings, unavailable provider.
- AST validation: duplicate keys, unknown transformer/operator, malformed template, invalid item scope, depth and node budget, overlarge arrays, invalid literal JSON, type mismatch, recursive extension registration duplicate IDs.
- Transforms: Unicode casing, literal replacement, invalid phone/country, international and national phone, exact rounding, JPY zero-decimal and three-decimal currency cases, invalid/overflow number, divide by zero, timezone and DST, empty arrays, stable unique and join.
- Conditions: nested all/any, short-circuit, missing not-equals false, decimal comparison, null semantics, typed booleans, invalid operator options.
- Compiler: typed scalar/nested output, mapping/filtering, safe template interpolation containing quotes/newlines/braces, exact decimal strings, omit policy only for object keys, deterministic output given frozen inputs and context.
- HTTP request planner: query encoding once, header CRLF rejection, forbidden header names, auth collision, body-format constraints, exact bytes and body size limits.
- Response classification: success, redirect, permanent errors, 429 Retry-After, 503, timeout, ambiguous connection failure, safe-only vs at-least-once vs receiver-idempotent retry, retry cap/jitter (inject clock/random source for tests).

### 17.2 WordPress integration tests

- Plugin works with WooCommerce absent; registration occurs once; install/migrate/deactivate/reactivate preserves expected state.
- WordPress post transition/user/comment event semantics. Source permission enforcement. Unavailable integrations are not fatal.
- WooCommerce classic and block checkout, guest/user, COD/prepaid, failed/paid/cancelled/completed, variable product, deleted product, Unicode order names, partial updates, HPOS on/off. Verify dedupe of same checkout, distinct real repeated status transitions, multiple flows independent.
- Concurrent inserts same dedupe hash -> one queued record. Concurrent workers -> one claim. Worker crash before scheduling -> watchdog recovers. Worker crash before/after HTTP -> unknown as specified; lease fencing rejects stale writer. Never hold lock across external I/O.
- Retry preserves original serialized body and target despite order edits and new flow revision; secret rotation works; revoke blocks. Pausing cancels pending and in-flight race documented. Erased request cannot replay. Test records do not affect live dedupe.
- Database encryption and key rotation, wrong key fails closed, no plaintext URL/token/body in DB, scheduler args or logs. Privacy erasure/export for registered and guest subjects. Response excerpts default off. Multisite per-site isolation and unsupported activation guard.
- Security: unauthorized REST requests, missing nonce, capability combinations, PII redaction, stored XSS, SSRF attempts (loopback, RFC1918, link-local, IPv6, mixed public/private DNS, redirect), invalid scheme, URL userinfo, CRLF headers, excessive input. Fake DNS and HTTP adapters in test context; ensure actual production transport uses safe WP HTTP API.

### 17.3 Admin E2E tests

1. Install standalone plugin and create post-published flow from empty state.
2. Build nested Woo order payload with map + join and converter chain; preview matches fixture; preview never sends.
3. Save incomplete draft; publish invalid draft fails with field paths; fix, publish, enable explicitly.
4. Trigger event and run scheduler using test transport; inspect delivered detail. Simulate retryable failure and advance fake clock; confirm same body. Simulate unknown; no safe-only resend.
5. Rotate/revoke credential; masked display; confirm secrets never returned. Pause/resume and replay confirmation. Check accessibility and localization.

### 17.4 Performance and release gates

Initial engineering targets (not measured guarantees): no outbound HTTP on source hooks; p95 capture overhead under 100 ms for one ordinary order with 10 lines/one flow on a documented reference environment; profile 10 flows and 100 items; queue processing stays bounded; pagination never loads request bodies; large retention cleanup in batches (e.g. 200 rows); test 10,000 historical delivery rows and 1,000 due rows for bounded query behavior. Record hardware, DB and versions with benchmark. No fatal errors, no critical security issues, no failing tests or lint, no actual external HTTP in CI, no untested trigger exposed. Verify installation zip on clean WP without Node/Composer. Run WordPress Plugin Check and document warnings. Declare HPOS compatibility only after both storage modes pass. Confirm minimum supported PHP/WP/Woo and Action Scheduler versions from actual lockfiles and test matrix.

## 18. Implementation roadmap and dependencies

Do not implement the full roadmap in one unreviewed coding-agent run. Each phase is a separately reviewable vertical slice with tests and a short report of what is implemented, deliberately deferred, and unverified. Do not fake working APIs or expose UI for unimplemented options.

| Phase | Scope | Acceptance gate |
|---|---|---|
| 0. Bootstrap and ADRs | Scaffold repo, toolchain, plugin lifecycle, capability plan, registry/domain contracts, architecture decision records | Plugin activates standalone; CI lint/tests; ADRs for vault, queue, capture, retry, compatibility |
| 1. Core engine | Typed data values, AST schema, resolver, registry, template, base converters, condition evaluator, fixture compiler and unit tests | Pure PHP fixture compiles expected JSON; no WP/Woo required for unit suite |
| 2. Durable vertical slice | Flow repository/revisions, encrypted vault, delivery/outbox schema, WordPress post trigger, queue, transport, worker, retry classifier, watchdog | Standalone post event → persisted → fake HTTP → history; concurrency/crash/security tests |
| 3. Admin MVP | REST permissions, flow editor, payload builder, transform/condition controls, preview, enable/publish, credentials, history and replay | Nontechnical user can configure post flow without PHP; preview and test clearly separated |
| 4. WooCommerce pilot | Hook adapters, HPOS-safe provider fields, order samples, collection map/filter, phone/date/currency converters, fixture and checkout tests | The §16 A reference payload matches expected values; classic/block checkout tests; WP-only still works |
| 5. Hardening and deployment | Privacy, environment safety, retention, health, compatibility matrix, performance, release zip, operational docs | Security/privacy/reliability gates pass; install on staging |
| 6. Agent-ready beta | Abilities API bridge, gated MCP interoperability, schema discovery, deterministic transform, draft proposal and synthetic preview | Permissions, output redaction and no-network/no-send invariants pass; optional adapter tested |
| 7. AI-assisted launch | Native AI Client adapter, prompt-to-draft, field transformer proposals, configuration diff and explicit approval | Fake model tests, schema validation, privacy/consent controls, works without AI; provider compatibility tested |
| 8. Expansion | API schema import, diagnosis, reusable schemas, richer enrichment, playground, forms, templates, Pro extension hooks; runtime AI last | Separate product validation and threat model; no dependency for core beta |

Phase 6 may be developed alongside hardening after the shared application services are stable. The core beta is Phases 0–6, public AI-assisted launch target includes Phase 7; Phase 8 is not a release blocker. The phase order and gates in `docs/ROADMAP.md` refine these scopes without weakening security. Phase 2 must implement basic encryption/policy before any real transport. Phase 3 must not expose a transport until state machine tests exist. Phase 4 may bring core collection transforms earlier if needed for the initial example. Prioritize a working standalone WordPress vertical slice before Woo-specific UI. Never implement external provider billing or licensing in engine domain. Commercial feature gates belong in separate extension registration/entitlement layer and must not compromise delivery reliability of existing queued work.

## 19. Open architecture decisions and product validation

The following are explicit design choices or unresolved facts, not validated customer requirements:

- Product name is frozen as Webhook Craft; public slug, trademark and domain clearance remain pending. Version floors, performance budgets, retention defaults and capability names require review. Renaming published stable IDs would require migrations.
- No live-site pilot is planned (decision D65). Provider contracts (Pabbly field mapping, Chatflow authentication, billable tasks) are not validated; a site owner configures their own receiver, and the plugin makes no claim about any specific provider. No real store or provider account was used in preparing this specification.
- Capture now vs later: chose synchronous bounded capture with async transport to guarantee frozen body. If business needs data populated by later hooks, use a dedicated event adapter with correct timing; do not quietly change event meaning. Advanced related-data enrichment and deferred capture warrant separate ADR.
- Delivery semantics: no exactly-once guarantee. Default `safe_only` is deliberately conservative, especially for WhatsApp. It may produce more manual-review outcomes than aggressive retry. Choose receiver-specific idempotency when documented.
- Vault provisioning: require explicit master key in MVP (§12); evaluate a lower-friction supported provisioning UX before commercial launch. Backup/restore must include external key. WordPress salts fallback is not enabled by default.
- SSRF: safe API and preflight DNS checks are not a total guarantee against DNS rebinding; hosting egress policy remains an operational defense. Do not expose endpoint management to untrusted roles.
- WordPress site scheduling depends on cron/loopback availability; real cron recommended. No guarantee that queued jobs run at exact scheduled second.
- No competitor feature claims or pricing embedded in technical contracts. Validate demand and existing implementations before commercial expansion.

## 20. Reference documentation (verified starting points)

- WordPress safe HTTP requests: https://developer.wordpress.org/reference/functions/wp_safe_remote_request/
- WordPress REST routes and permissions: https://developer.wordpress.org/rest-api/extending-the-rest-api/routes-and-endpoints/
- Action Scheduler API: https://actionscheduler.org/api/
- Action Scheduler usage/embedding: https://actionscheduler.org/usage/
- WooCommerce HPOS extension recipe: https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/
- WooCommerce Blocks checkout hook reference: https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/client/blocks/docs/third-party-developers/extensibility/hooks/actions.md

These references establish the platform approach. Implementation must verify hook signatures, supported versions and package licenses from pinned dependencies. Other architecture elements are proposed engineering specifications, not statements of existing plugin functionality.


## 21. AI-ready architecture (normative)

The product is deterministic by default. AI proposes validated configuration, never executable PHP or JavaScript. External agents, React UI and REST use the same application commands and queries; no parallel implementation of the engine. See `docs/AI_READINESS.md` for the detailed boundary, abilities, data contracts, privacy and tests. Build registry schemas, stable IDs, structured errors, dry-run traces and synthetic fixtures in Phase 1, not as a later retrofit. Abilities are optional platform adapters; the base engine runs without them. Model calls are opt-in, only for explicitly requested setup/diagnosis; runtime AI is outside MVP and requires a separate execution contract. Neither AI nor MCP is a prerequisite for delivering a webhook.

### 21.1 Machine-readable catalog contract

Each registry entry exposes stable ID, implementation/version, localized label, stable machine description, typed input/output schema, options schema, UI hints (separate), examples using synthetic values, availability, sensitivity and side-effect classification. Triggers declare their options and permitted provider scopes; fields declare sensitivity and source permission requirements. A transformer may be deterministic relative to its explicit locale/timezone/clock context; never promise reproducibility if time is implicit. JSON Schema shape validation is separate from semantic validation (registry, reference scopes, types, permissions and limits). Generate TypeScript types from the versioned schema where feasible; the PHP validator is authoritative. Treat model-generated AST exactly as untrusted manual input. Keep incompatible schema changes versioned and migrate explicitly.

### 21.2 Service boundary

Introduce catalog query, validate definition, preview payload, transform supplied sample, propose configuration, create/update disabled draft, and redacted delivery diagnostic services. A draft proposal contains candidate definition or constrained patch, base revision/hash, assumptions, unresolved questions, validation errors and a diff; it never contains credentials or authorizes an endpoint. Apply requires normal draft permissions and explicit review in admin for embedded AI. Separate publication, activation, endpoint credentials, test send and replay remain manual actions. Existing flow changes use optimistic concurrency. A generated destination may be represented only as an unresolved suggestion; URL entry/approval and credentials remain explicit user steps. No network in previews, validation, or deterministic transform abilities.

### 21.3 Platform references for implementation

- WordPress scripts: https://developer.wordpress.org/block-editor/reference-guides/packages/packages-scripts/
- Dependency extraction: https://developer.wordpress.org/block-editor/reference-guides/packages/packages-dependency-extraction-webpack-plugin/
- DataViews: https://developer.wordpress.org/block-editor/reference-guides/packages/packages-dataviews/
- Package compatibility: https://developer.wordpress.org/block-editor/reference-guides/packages/
- Abilities API: https://developer.wordpress.org/apis/abilities-api/
- Registration: https://developer.wordpress.org/reference/functions/wp_register_ability/
- MCP adapter: https://developer.wordpress.org/news/2026/02/from-abilities-to-ai-agents-introducing-the-wordpress-mcp-adapter/
- AI Client entry point: https://developer.wordpress.org/reference/functions/wp_ai_client_prompt/
- AI plugin example: https://developer.wordpress.org/news/2026/07/build-your-first-ai-powered-wordpress-plugin/

These were reviewed as platform documentation for v2; implementation must pin and test exact supported versions, registration flags, authentication, schemas and package exports. No external agent session or live provider was exercised for this specification.
