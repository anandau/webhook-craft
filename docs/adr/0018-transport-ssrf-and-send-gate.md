# ADR-0018: Transport, SSRF checks and the send gate (checkpoint 2D)

- Status: **Accepted with corrections** (D30: B, 2026-12-18, PR #23). It records D26 (address pinning), D27 (origin reset), D28 (ports) and D29 (the one cURL call), and applies D23 (send gate). The correction (review finding F1): proxy environment variables also hold deliveries (§2).
- Date: 2026-12-18
- Relates to: ARCHITECTURE.md §10, §12 (staging and cloning), §15 and §17.2; ADR-0004 (outbox and retry), ADR-0016 (static destination policy), ADR-0017 (queue and worker); `docs/PHASE_2_PLAN.md` checkpoint 2D.

## Context

After checkpoint 2C, deliveries are claimed and classified against a transport contract, but only a test fake implements it and production wires no worker. ARCHITECTURE.md §10 requires `wp_safe_remote_request` with no redirects, TLS verification, a bounded timeout and response size, and checks of every DNS answer. It also says WordPress's safe API alone does not stop DNS rebinding, and that hostname validation must fail closed. §12 and §15 require sending to stay off on non-production sites and after a clone, and old work not to be resent after a reactivation without an acknowledgement. D23 chose an explicit opt-in.

## Decision

### 1. Transport (`Infrastructure\Http\WordPressTransport`)

For each request:

1. The URL passes the static endpoint policy again (ADR-0016), including the port rule (§4). A failure is `blocked`.
2. A host name is resolved through `ResolverInterface`. `SystemResolver` asks for A and AAAA records separately, with `dns_get_record()`. Both lookups must succeed, and an empty answer is a failure. A failure is proven not sent (`webhook_craft_dns_failed`), so it is retried while attempts remain. An IP literal is not resolved.
3. Every address must be public by the same rule as IP literals (`UrlPolicy::public_ip`). One non-public address, loopback, private, link-local, shared, unique-local, IPv4-mapped or unspecified, makes the request `blocked` with `webhook_craft_destination_not_public`. It is never retried.
4. The request goes through `wp_safe_remote_request()` with:
   - the frozen method, headers and exact body bytes, and the request's timeout;
   - `redirection` 0, `sslverify` true, `reject_unsafe_urls` true;
   - `limit_response_size` 64 KiB, `blocking` true, no cookies;
   - the user agent `Webhook-Craft/<version>`, without the site's address.

   For this request only, the plugin re-applies its arguments last on `http_request_args` and forces `https_ssl_verify` to true. Another plugin can neither relax these options nor add headers. The hooks are removed afterwards.
5. **Address pinning (D26).** On WordPress's own `http_api_curl` action, for this request's URL only, the cURL handle gets `CURLOPT_RESOLVE` for the host and port and one checked address, IPv4 first. cURL then connects only to an address that was checked, so a name that changes between the check and the connection cannot redirect the request. The hook fires before cURL writes anything. If the handle is not a cURL handle or cURL does not accept the option, the hook throws a Requests exception, WordPress returns it as an error, and the delivery is proven not sent (`webhook_craft_pin_failed`).

   **The one cURL call (D29).** WordPress has no HTTP API argument that pins an address. Connecting to the address with a `Host` header would break SNI and certificate checks. So this `curl_setopt()` on WordPress's own handle, through core's documented hook, is the only cURL function the plugin calls. The coding standard and Plugin Check flag every cURL function (`WordPress.WP.AlternativeFunctions.curl_curl_setopt`; Plugin Check reports it as an error). That one line therefore carries a single inline `phpcs:ignore` for that sniff, with its reason. The sniff is not excluded in the ruleset, because Plugin Check uses its own ruleset and a file-wide exclusion would hide future cURL use. Plugin review may still ask about it; this section and the inline reason answer it.
6. The status and `Retry-After` are kept. The body is never read or stored.

Failures are classified conservatively:
- cURL errors before any request byte is written are proven not sent: 6 (name), 7 (connection) and TLS handshake errors (35, 51, 53, 54, 58, 59, 60, 66, 77, 83, 90, 91).
- A timeout (28) is `unknown` (`webhook_craft_timeout`), and so is every other failure (`webhook_craft_transport_error`).
- A status outside 100–599, or none, is `unknown` (`webhook_craft_response_malformed`).

`TransportResult` gains a `blocked` kind, which the classifier maps to `blocked` in every retry mode.

### 2. Send gate (`Infrastructure\System\SiteSendGate`; D23, D26)

Sending is off unless every condition holds. The first that fails is the reason, a stable code, shown on the health screen:

| Order | Reason | Condition |
|---|---|---|
| 1 | `webhook_craft_not_production` | `wp_get_environment_type()` is `production` |
| 2 | `webhook_craft_outbound_disabled` | The constant `WEBHOOK_CRAFT_OUTBOUND_ENABLED` is defined as `true` (strictly) |
| 3 | `webhook_craft_origin_unrecorded`, `webhook_craft_origin_mismatch` | The site matches its recorded origin (§3) |
| 4 | `webhook_craft_resume_required` | No resume acknowledgement is pending (§3) |
| 5 | `webhook_craft_curl_unavailable` | WordPress's HTTP library will use cURL over TLS (`WpOrg\Requests\Transport\Curl::test`), and `CURLOPT_RESOLVE` exists (D26) |
| 6 | `webhook_craft_proxy_configured` | No proxy is configured, neither by WordPress's proxy constants nor by the environment variables cURL reads for HTTPS (`https_proxy`, `HTTPS_PROXY`, `all_proxy`, `ALL_PROXY`; a blank value counts as unset). A proxy would resolve the name itself and bypass the pin (D26, D30). A set variable holds deliveries even if `NO_PROXY` might exempt the host |

While the gate is closed:
- the worker leaves deliveries `queued` or `retry_wait`, with no attempt: they are held, never failed;
- the dispatcher schedules no first attempt;
- the watchdog schedules nothing, but still expires leases.

When the gate opens, the watchdog schedules the due deliveries within its interval.

### 3. Origin and resume acknowledgement (D27; §12, §15)

- **Origin.** The origin is the home URL's host, port and path, lowercased, without the scheme or a trailing slash. It is recorded once, in option `webhook_craft_origin`: on activation, or on the first boot of a current schema without one. It is never replaced automatically. A clone or a move then no longer matches.
- **Resume acknowledgement** (`Infrastructure\System\ResumeHold`; review finding F3):
  - Activation first places a hold, option `webhook_craft_resume_required` = `unverified`, and confirms it was stored. If it cannot be stored, activation fails.
  - On a current schema, the hold is then settled. It is lifted when no delivery is waiting (`queued` or `retry_wait`). It becomes `required` when deliveries are waiting.
  - If the schema is not current, or the queue cannot be read, it stays `unverified`. Each later boot on a current schema settles it, so a migration that fails during activation cannot skip the check.
  - Any stored value holds deliveries. A write that fails leaves the stronger state.
  - A reactivation therefore never resends old work without an acknowledgement.
- **Until Phase 3.** Phase 3 adds an acknowledgement screen. Until then, the acknowledgement is a documented operator step (D27):
  - after a deliberate move, delete `webhook_craft_origin`, and the next request records the new origin;
  - to resume after a reactivation, delete `webhook_craft_resume_required`.

### 4. Ports (D28)

An explicit port must be 443 or 8080, the HTTPS ports `wp_safe_remote_request` accepts. Another port is rejected at publish, when planning and before sending, with `webhook_craft_url_port_not_allowed`.

### 5. Production wiring

When the schema is current:
- `webhook_craft_deliver` runs the worker with the WordPress transport, the system resolver and the site gate. A failure the worker throws is recorded in health as a stable code, never as a message or stack. The lease then expires, and the watchdog decides.
- On admin and cron requests after `action_scheduler_init`, the recurring `webhook_craft_watchdog` job is ensured. A failure is recorded in health.
- The dispatcher schedules the first attempt of each new delivery while the gate is open.
- Deactivation cancels all of these (ADR-0017 §2).

The health screen shows "Outbound delivery" as On or Held, with the reason.

## Consequences

- Real webhooks can be sent, but only from a production site whose operator defined `WEBHOOK_CRAFT_OUTBOUND_ENABLED`, whose URL matches its origin, and whose WordPress uses cURL without a proxy. Everything else holds deliveries visibly.
- DNS rebinding cannot redirect a request after the check, because cURL connects only to a checked address. WordPress's own `wp_http_validate_url` check still runs as defence in depth. Network egress restrictions remain recommended in production (§10).
- Sites without cURL, or behind an HTTP proxy, cannot send in this version (D26).
- The cURL handle is checked only through WordPress's hook. If another HTTP transport replaced cURL after the gate's check, the hook would not fire and the request would go out unpinned, though still to an address checked moments before. The gate's check that WordPress will use cURL makes this unlikely.
- A legitimate move or a reactivation with waiting work needs a manual option deletion until Phase 3 (D27).
- Destinations on ports other than 443 and 8080 can no longer be published, and existing flows that use them are blocked at send (D28).

## Out of scope

- REST, the admin UI, the acknowledgement screen, test sends, replay, pause and resume commands (Phase 3).
- Retention and privacy erasure (Phase 5).
