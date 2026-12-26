# Alpha testing guide (0.1.0-alpha.1)

For WPVibes team members testing the first alpha of Webhook Craft. It takes about 20 minutes to set up and then you can test at your own pace.

## Ground rules

- **Test sites only.** Use a local site (Local, wp-env, Studio, DDEV) or a staging site that holds **only made-up data**. Never install the alpha on a live store or on a copy of one, and never use real customer data.
- **Don't share the zip outside the team.** The name and slug are not cleared yet, and the plugin isn't published anywhere.
- **Use test receivers.** Send only to a receiver you control or to a request inspector (see step 4), and only made-up data.
- **Never paste secrets or customer data** in a bug report: no master keys, passwords, API tokens, full webhook URLs with tokens in them, or real names, emails and addresses.

## 1. What you need

- WordPress 6.6 or later, PHP 8.1 or later, cURL, and no HTTP proxy.
- Optional: WooCommerce 9.0 or later, for the order triggers.
- Optional: WordPress 6.9 or later for the agent tools, and WordPress 7.0 or later for the AI assistant.

## 2. Install

1. In the admin, go to **Plugins > Add New > Upload Plugin**, choose `webhook-craft-0.1.0-alpha.1.zip`, then **Activate**.
2. Create a master key. It encrypts flows, credentials and saved requests. On a Mac or Linux terminal:

    ```sh
    openssl rand -base64 32
    ```

3. Add it to `wp-config.php`, above `/* That's all, stop editing! */`:

    ```php
    define( 'WEBHOOK_CRAFT_MASTER_KEY', 'the value printed above' );
    ```

    Without it you can look around, but you can't save flows.

4. Open **Webhook Craft > Status**. Every line should be green, apart from **Outbound delivery**, which stays held until step 3.

## 3. Let the test site send

The plugin refuses to send from anything that isn't clearly a production site, so a staging copy of a real shop never sends duplicate webhooks. On your **test site with made-up data only**, add to `wp-config.php`:

```php
define( 'WP_ENVIRONMENT_TYPE', 'production' );
define( 'WEBHOOK_CRAFT_OUTBOUND_ENABLED', true );
```

Many local tools set `WP_ENVIRONMENT_TYPE` to `local` for you; change that line instead of adding a second one. **Status > Outbound delivery** should now say sending is allowed. If not, it names the reason.

Deliveries are sent by background jobs that WP-Cron runs when someone loads a page. On a quiet local site, reload any page to nudge them along, or run `wp cron event run --due-now`.

## 4. Get a test receiver

Destinations must be public `https://` addresses. `localhost` and private addresses are refused on purpose. The easiest option is a free request inspector such as [webhook.site](https://webhook.site): open it, copy your unique URL, and use it as the flow's destination. Every request your flow sends shows up there, with headers and body. Send it made-up data only, as anyone with your URL can read it.

To test a receiver that fails, most inspectors let you set the response status, for example 500 or 401.

## 5. What to test

Work through as many of these as you can. Note anything confusing, not only things that break.

**Flows**

1. Create a flow with **Add flow**: pick a trigger (for example _Post published_), add a condition, build the payload field by field, set the destination, preview, publish and turn it on. Then fire the trigger and check the request arrives.
2. Edit a published flow, save the draft, and check the live version keeps sending the old setup until you publish. Try **Discard edits** on a draft.
3. Write a payload as JSON instead of field by field.
4. Format fields: open a payload field's drawer and add formatting steps (for example capitals, a date format, a phone number in international format). Check the preview shows what you expect.
5. Try something wrong on purpose: an `http://` address, a missing required field, a bad JSON payload. Is the message clear, and does it point to the right place?

**WooCommerce** (if installed)

6. Place made-up orders through both the classic and the block checkout, with a test payment method such as _Cash on delivery_. Check which triggers fire: submitted, paid, completed, cancelled.

**Credentials**

7. Add a credential (for example a bearer token), use it on a flow, then replace it and revoke it. Check the receiver gets the right header each time.

**Deliveries and failures**

8. Set your receiver to answer 500, then 401, then 429. Read each delivery's screen: does it explain what happened and what to change?
9. Replay a delivery. Cancel a delivery that is waiting to retry.
10. Pause sending under **Settings > Sending**, fire a few events, then resume, and try both _send_ and _cancel_ for the waiting deliveries.

**Status and settings**

11. Check **Status** with something wrong (remove the master key, pause sending). Download diagnostics and look at what it contains.
12. Change the retention period. Try the privacy exporter and eraser under **Tools**.

**Agent tools and AI assistant (experimental, optional)**

13. On WordPress 6.9 or later: turn on an agent tool group under **Webhook Craft > Status > Agent access**. See [AGENT_ACCESS.md](AGENT_ACCESS.md).
14. On WordPress 7.0 or later with your **own** AI provider key in **Settings > Connectors**: turn on the AI assistant, try **Create with AI** on the Flows screen and **Ask AI to format this field** in a payload field's drawer. See [AI_ASSISTANT.md](AI_ASSISTANT.md). Your provider may charge a few cents per request. Type only made-up details into your requests.

## 6. Known limitations in this alpha

- The **AI assistant is experimental.** It has only been tested against a stand-in provider, not a real one. Expect rough edges and tell us how the proposals look.
- Only administrators can open Webhook Craft. Other roles need capabilities given with a role editor (see [OPERATIONS.md](OPERATIONS.md#10-who-can-use-webhook-craft)).
- Response bodies are not stored. A delivery is judged by its status code only.
- By default a send is retried only when it surely didn't reach the receiver. A timeout ends as _unknown_ and is not resent unless you replay it, or the flow is set to _at least once_.
- English only; translations are not ready.
- Upgrading from this alpha to later alphas should keep your data, but it isn't guaranteed. Keep your master key: without it a site's flows and credentials can't be read.

## 7. Reporting a problem

Post it in the team's testing channel. Include:

- **What you did:** the steps, in order.
- **What you expected** and **what happened.**
- **Versions:** WordPress, PHP, WooCommerce (if any), browser.
- **A screenshot**, with any URL, token or personal detail covered.
- If it's about a delivery: its delivery ID and the error code on its screen, and **Status > Download diagnostics**. The diagnostics file holds no addresses, payloads, personal data or secrets.

Don't include master keys, credentials, full webhook URLs or real customer data.

## 8. Removing the alpha

Deactivating stops everything and keeps your data. To remove the data too, turn on **Settings > Data > Delete all Webhook Craft data when the plugin is uninstalled** before you delete the plugin, then remove the `WEBHOOK_CRAFT_*` lines from `wp-config.php`.
