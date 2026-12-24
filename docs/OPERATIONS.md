# Operations guide

For site owners and administrators who run Webhook Craft. Versions that were tested are in [COMPATIBILITY.md](COMPATIBILITY.md). The plugin is a pre-release: it is not published on WordPress.org.

## 1. Install

1. Build the zip with `tools/build-zip.sh` (see [DEVELOPMENT.md](DEVELOPMENT.md#release-packaging)), or take one built by CI (artifact `release-zip`).
2. In the admin, go to **Plugins > Add New > Upload Plugin**, choose the zip, then **Activate**. With WP-CLI: `wp plugin install webhook-craft-<version>.zip --activate`.
3. The zip is complete: the server needs no Node, Composer or build step.
4. Add the master key (section 2). Until then, **Status > Master key** shows it as missing; flows cannot be saved, because they are stored encrypted, and nothing is sent.
5. Open **Webhook Craft > Status** and check that every line is green, apart from "Outbound delivery", which stays held until section 3.

WooCommerce is optional. Its order triggers appear when it is active and disappear, without errors, when it is not.

## 2. The master key

The master key encrypts flows, credentials and the requests saved for each delivery. It is never stored in the database, and there is no fallback without it.

**Create it** once, as 32 random bytes in base64:

```sh
openssl rand -base64 32
```

**Configure it** in `wp-config.php`, above the line `/* That's all, stop editing! */`:

```php
define( 'WEBHOOK_CRAFT_MASTER_KEY', 'the value printed above' );
```

An environment variable of the same name also works when the constant is not defined.

**Back it up.**
- Keep a copy in a password manager or secret store, apart from your database backups.
- A database backup without the key cannot be read: flows, credentials and saved requests would be lost.
- A key that leaks together with a database backup exposes the credentials in that backup. If that happens, rotate the key and replace the credentials at the services they belong to.

**Rotate it:**
1. Create a new key.
2. Move the current value to `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS`, and put the new value in `WEBHOOK_CRAFT_MASTER_KEY`.
3. A background job re-encrypts everything with the new key. **Status > Awaiting re-encryption** counts down to 0.
4. Remove `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS` only once that count is 0.

## 3. Allow sending

Requests are sent only when all of these hold. The first one that does not is shown on **Status** as the reason sending is held:

1. Sending is not paused (section 6).
2. The site is a production site: `WP_ENVIRONMENT_TYPE` is `production`, which is WordPress's default.
3. Sending is turned on in `wp-config.php`:

   ```php
   define( 'WEBHOOK_CRAFT_OUTBOUND_ENABLED', true );
   ```

4. The site address matches the one recorded at activation (section 7).
5. No resume is pending after a reactivation (section 6).
6. WordPress sends with cURL, and no HTTP proxy is configured: the plugin pins the address it checked, which a proxy would bypass.

While sending is held, deliveries wait in the queue. Nothing is lost or failed. Deliveries still waiting after 7 days are cancelled without being sent, with the reason `webhook_craft_waiting_expired`.

Destinations must be public `https://` addresses. Private, local and reserved addresses are refused when a flow is published and again before each send. TLS certificates are always verified.

## 4. Real cron

Deliveries are sent by Action Scheduler jobs, which WP-Cron runs, and WP-Cron runs only when someone visits the site. On a quiet site deliveries can wait for the next visit; on a busy one, WP-Cron adds work to page loads.

For timely deliveries, run cron from the server and turn off the visitor-triggered runs:

```php
// wp-config.php
define( 'DISABLE_WP_CRON', true );
```

```cron
* * * * * cd /path/to/wordpress && wp cron event run --due-now --quiet
```

Without WP-CLI, request `https://example.com/wp-cron.php?doing_wp_cron` every minute instead. **Status** shows whether WP-Cron is disabled and whether the watchdog is scheduled.

## 5. Monitor the queue

- **Status screen:** waiting deliveries and the oldest waiting time, the send gate, Action Scheduler, the watchdog, failed captures, re-encryption, retention and the WooCommerce integration.
  - **Overdue deliveries** counts deliveries that have been due for more than 15 minutes. Any number above zero shows a warning: the background jobs are not running, usually because WP-Cron is not triggered (see [Real cron](#4-real-cron)) or the site cannot call itself (WordPress **Tools > Site Health** reports this as a failed loopback request).
  - **Failed or uncertain (last 24 hours)** counts live deliveries that ended `failed` or `unknown`. A warning links to the failed deliveries.
- **Admin menu badge:** users who can read the delivery logs see a red count next to **Webhook Craft** when live deliveries failed or ended uncertain in the last 24 hours. The count is refreshed at most every five minutes.
- **A delivery's screen** explains its last result in words, such as "the receiver refused the credentials" for HTTP 401, and says what to change. A failed delivery that was not retried because the flow retries only when it is sure the receiver did nothing says so, and names the **Retry** setting on the flow's **Delivery** tab.
- **Diagnostics:** **Status > Download diagnostics** saves a JSON file with versions and health. It holds no addresses, payloads, personal data or secrets, so it can be attached to a support request.
- **Deliveries screen:** each delivery with its attempts, HTTP status and error code.
- **WP-CLI:** each command prints JSON. A failure exits nonzero with a stable code, so the commands can be scripted:

  ```sh
  wp webhook-craft health
  wp webhook-craft reconcile --limit=100   # stuck sends become "unknown" (never resent); due deliveries are scheduled
  wp webhook-craft prune --dry-run         # what retention would remove
  ```

Every five minutes, the watchdog marks sends whose worker died as `unknown`, and schedules due deliveries. A delivery in `unknown` may have reached the receiver. It is never resent automatically; replay it from its screen if needed.

## 6. Pause and resume

- **Pause:** **Settings > Sending > Pause sending**, or `wp webhook-craft pause`. Events are still captured and queued; nothing is sent. A request that is already being sent when you pause is not stopped: it finishes, and its attempt is recorded as usual.
- **Resume:** **Settings > Sending > Resume sending…**, or `wp webhook-craft resume --confirm`. If deliveries are waiting, choose what happens to them: `--waiting=send` or `--waiting=cancel`.
- **After a reactivation:** when the plugin is reactivated while deliveries were waiting, sending stays held until an administrator resumes it in the same way. Old events are never sent without someone deciding to.

## 7. After a site move or a copy

The plugin records the site address (host and path) at activation. If the address changes, as on a staging copy, a clone or a migration, sending is held with `webhook_craft_origin_mismatch`. This means a copy of a live site does not send duplicate webhooks.

- **On a copy that must not send:** leave it held. Better still, set `WP_ENVIRONMENT_TYPE` to `staging`, or remove `WEBHOOK_CRAFT_OUTBOUND_ENABLED`.
- **On the real site after a move:**
  1. Confirm the master key moved with it (**Status > Master key: ready**).
  2. Record the new address: **Settings > Sending > Record this site address…**, or

     ```sh
     wp webhook-craft resume --confirm --record-origin --waiting=send
     ```

     Use `--waiting=cancel` to drop what waited during the move.
- **If the master key did not move:** restore it from your backup before anything else. A new key cannot read the old data.

## 8. Retention and privacy

- **Retention:** finished deliveries and their attempts are kept for 30 days by default, adjustable from 1 to 90 days under **Settings > Data**.
  - Purging runs in small batches in the background.
  - A replayed delivery is purged together with its replays.
  - To purge sooner, lower the period, or run `wp webhook-craft prune`, which asks for confirmation.
- **Privacy:** the plugin registers with WordPress's personal-data exporter and eraser (**Tools > Export Personal Data** and **Erase Personal Data**), and adds suggested text to **Settings > Privacy > Policy Guide**. Requests already sent cannot be recalled from their receivers.

## 9. Uninstall

- **Deactivating** stops capture and sending. Nothing is deleted.
- **Deleting** the plugin keeps all its data by default, so a reinstall continues where it stopped.
- To delete the data too, first turn on **Settings > Data > Delete all Webhook Craft data when the plugin is uninstalled**, then delete the plugin. That removes the plugin's own tables, options, capabilities and scheduled actions on the site, and nothing that belongs to other plugins.
- On multisite, uninstall cleans each site where the option was turned on.
- After deleting the data, remove `WEBHOOK_CRAFT_MASTER_KEY`, `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS` and `WEBHOOK_CRAFT_OUTBOUND_ENABLED` from `wp-config.php`.

## 10. Who can use Webhook Craft

Only administrators can open Webhook Craft. On activation, the plugin gives the administrator role its own capabilities, one per area:

| Capability | Lets a user |
| --- | --- |
| `webhook_craft_manage_flows` | create, edit, publish, enable and disable flows |
| `webhook_craft_manage_credentials` | add, replace and revoke credentials |
| `webhook_craft_view_logs` | read the Deliveries screen and each delivery's attempts |
| `webhook_craft_send_tests` | send a test request from a flow |
| `webhook_craft_replay` | cancel and replay deliveries |
| `webhook_craft_manage_settings` | pause and resume sending, and change data and agent settings |
| `webhook_craft_view_sensitive` | reveal a stored request, which can hold customer data |

To let someone else in, give their role the capabilities they need with a role editor plugin. For example, to let a shop manager check why an order webhook failed without changing anything, give the **Shop manager** role `webhook_craft_view_logs` only. Webhook Craft then shows them the Deliveries screen and nothing else.

Give `webhook_craft_view_sensitive` and `webhook_craft_manage_credentials` only to people who may see customer data and secrets. Removing the plugin's data on uninstall also removes these capabilities from every role.
