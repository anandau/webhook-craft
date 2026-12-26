=== Webhook Craft ===
Contributors: wpvibes
Tags: webhooks, woocommerce, automation, integration, api
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0-alpha.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Build outbound webhooks from WordPress and WooCommerce events, shape their JSON in a visual builder, and deliver them reliably.

== Description ==

**Pre-release.** This build is not submitted to WordPress.org. The plugin name and slug are still being cleared, so do not publish this readme or the zip.

Webhook Craft sends an HTTP request to an address you choose when something happens on your site: a post is published, a user registers, a comment is approved or, with WooCommerce, an order is submitted, paid, completed or cancelled.

* **Flows.** Each flow has one trigger, optional conditions, a payload built field by field or written as JSON, and a destination: an HTTPS address, a method, headers and authentication.
* **Preview before publishing.** The preview builds the exact request from a sample, without sending it. Saving, previewing and importing never send a request.
* **Careful delivery.** Each event is saved first and sent in the background by Action Scheduler, with a stable delivery ID for deduplication on the receiving side and a history of every attempt. Successful delivery cannot be guaranteed, and a receiver may see the same delivery more than once. By default (`safe_only`), a send is retried only when it provably did not reach the receiver; a timeout or other unclear result is marked *unknown* for you to review, and is not resent automatically. A flow can opt in to `at_least_once`, which also retries timeouts and server errors, at the risk of repeating the receiver's action.
* **Safe by default.** Secrets are encrypted with a master key you provide outside the database. Requests go only to public HTTPS addresses. Sending is held on staging copies, on clones and after a site move until an administrator confirms it.
* **WooCommerce optional.** The plugin works without WooCommerce. With it, order triggers are added; HPOS and the block checkout are supported.
* **Operations.** Pause and resume, replay, a status screen, a diagnostics download, retention of 1 to 90 days, the WordPress privacy exporter and eraser, and WP-CLI commands (`wp webhook-craft`).
* **AI assistant (optional, WordPress 7.0+).** Describe a flow in your own words, or ask how one payload field should be formatted, and the AI provider you set up in **Settings › Connectors** proposes a draft. You review the proposal, with a preview on made-up data, before it is saved as a draft. The assistant never publishes, enables or sends anything, and never sets a destination or a credential. It is off by default and limited to 10 requests an hour per administrator.
* **Agent tools (optional, WordPress 6.9+).** AI agents signed in as a user of your site can discover triggers and fields, check and preview flows with made-up data, read flows without their destinations, prepare drafts and explain failed deliveries, through the WordPress Abilities API and, if you choose, MCP clients through the MCP Adapter plugin. Every group is off by default, each call checks the user's permissions, is limited and logged, and no tool can send, publish, enable, replay or read a credential.

= What is not included =

* No request is ever sent until the site is a production site, outbound delivery is turned on in `wp-config.php` and a master key is configured.
* No AI in event handling or delivery: an AI provider is contacted only when an administrator who turned the assistant on presses its button. The optional agent tools only answer agents you connect yourself.
* No API keys for AI providers are stored by this plugin; WordPress keeps them in **Settings › Connectors**.
* Response bodies are not stored. A response is judged by its status code and its `Retry-After` header.

= External services =

Webhook Craft connects only to the addresses that administrators enter as flow destinations, and sends them the data their flows define, when the flow's trigger fires or when an administrator sends a test or a replay. It collects no usage data. Check the terms and privacy policy of each service you send data to.

**AI provider (optional).** If an administrator turns on the AI assistant under **Webhook Craft › Status**, each press of *Propose* calls, through the WordPress AI Client, the AI provider the site set up in **Settings › Connectors** (for example OpenAI, Anthropic or Google, chosen by the site, not by this plugin): once, and once more if the first reply is not in the expected format. Each call sends the administrator's request text exactly as typed, a description of the plugin's triggers, fields and formatting steps, and for an existing flow its setup without its destination, headers and authentication, with web and email addresses withheld; other text typed into the payload is sent as it is. The plugin does not look up orders, users, comments, posts, delivery contents, stored credentials or the site address for the request, so do not type personal data or secrets into the request or into payload text. The provider may charge for each call under its own terms. Nothing is sent while the assistant is off, which is the default. Read the terms and privacy policy of the provider you connect.

== Installation ==

1. Upload the plugin through **Plugins > Add New > Upload Plugin**, or extract the zip into `wp-content/plugins/`, and activate it. No build step is needed.
2. Add a master key to `wp-config.php`: 32 random bytes, base64 encoded, for example from `openssl rand -base64 32`:
   `define( 'WEBHOOK_CRAFT_MASTER_KEY', '...' );`
   Keep a copy somewhere safe, apart from your database backups. Without it, stored credentials and saved requests cannot be read.
3. To allow sending on a production site, also add:
   `define( 'WEBHOOK_CRAFT_OUTBOUND_ENABLED', true );`
4. Open **Webhook Craft** in the admin menu, create a flow, preview it with a sample, then publish and enable it.

A real server cron is recommended on busy sites, so that deliveries do not wait for visitors.

== Frequently Asked Questions ==

= Is WooCommerce required? =

No. WordPress triggers work on their own; WooCommerce adds order triggers when it is active.

= Why are my deliveries waiting? =

The **Status** screen shows why sending is held: the site is not a production site, outbound delivery is not turned on, the site address changed, sending is paused, or the plugin was reactivated while deliveries were waiting. Held deliveries are sent once the cause is resolved. Deliveries still waiting after 7 days are cancelled without being sent.

= Can a delivery be sent twice? =

It can happen: under the optional `at_least_once` policy a send that timed out is retried, although the receiver may have processed it, and an administrator may replay a delivery by hand. Each request carries the header `X-Webhook-Craft-Delivery-Id`, which stays the same for every attempt of a delivery; the receiver can use it to ignore duplicates.

= What does *unknown* mean? =

The plugin cannot tell whether the receiver got the request, for example after a timeout. Under the default policy it is not resent automatically: check with the receiver, then replay it from its delivery screen if needed.

= Can an AI agent use Webhook Craft? =

On WordPress 6.9 or later, yes, if you allow it. Under **Status > Agent access**, turn on only the groups of tools you need; everything is off by default. The agent signs in with an application password (which needs HTTPS) as a user with the plugin's capabilities. To offer the tools to MCP clients, install the MCP Adapter plugin and turn on **Also offer to MCP clients**; draft writing is never offered to MCP. Revoke the application password or turn a switch off to stop it.

= What does the AI assistant need, and what does it send? =

WordPress 7.0 or later, an AI provider set up in **Settings › Connectors**, and the switch under **Webhook Craft › Status › AI assistant**, which is off by default. Only administrators can use it. What it sends is listed under *External services* above; the plugin keeps a record of each proposal (who, when, the outcome and token counts), never its text. A proposal is only ever saved as a draft: you enter the destination and publish yourself.

= What happens to my data when I delete the plugin? =

It is kept, unless you turn on **Delete all Webhook Craft data when the plugin is uninstalled** under **Settings**.

== Changelog ==

= 0.1.0-alpha.1 =
* First alpha, for internal testing on test sites with made-up data. Not published.

= 0.1.0 =
* Pre-release for testing. Not published.
