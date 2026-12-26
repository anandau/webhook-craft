# AI assistant

Webhook Craft can ask an AI model to propose a flow, or to propose how one payload field should be formatted. You describe what you want in your own words; the assistant proposes; you review the proposal and decide whether to save it as a draft.

The assistant never publishes or enables a flow, never sends a webhook or a test, and never sets a destination or a credential. A person always enters the destination and publishes.

It is **off by default**. A site that never turns it on contacts no AI provider.

Design records: ADR-0032 (the proposal service), decisions D93–D97, D101 and D102.

## What you need

- **WordPress 7.0 or later.** The assistant uses the WordPress AI Client, which WordPress 7.0 added. On earlier versions the AI assistant card on the Status screen says so, and everything else works as usual.
- **An AI provider set up in WordPress.** Go to **Settings › Connectors** and connect a provider, such as OpenAI, Anthropic or Google, with your own account and key. WordPress keeps the key; Webhook Craft never stores or sees it. The provider may charge for each request under its own terms.
- **An administrator.** The assistant needs both *manage flows* and *manage settings*, which only administrators have by default.

If the site turns AI off for all plugins (with the `WP_AI_SUPPORT` constant or the `wp_supports_ai` filter), the assistant stays unavailable and the card says so.

## Turn it on

1. Go to **Webhook Craft → Status → AI assistant**. The card shows its state in plain words: needs WordPress 7.0, AI turned off for this site, no provider in Settings › Connectors, off, or on with the provider's name.
2. Read the disclosure, tick **Let administrators use the AI assistant**, and save.

Checking the state never contacts the provider, so opening the screen costs nothing.

## Create a flow with AI

1. On **Flows**, press **Create with AI** (or, with no flows yet, **Describe it to the AI assistant**).
2. Describe the flow, for example: *Send each new WooCommerce order that is paid to my CRM, with the customer's email and the order total.* Up to 2,000 characters.
3. Press **Propose**. The review shows:
   - **Still to do:** always *Enter the destination URL, and its authentication if the receiver needs it* first, then anything the model could not decide.
   - **Assumptions** the model made.
   - **Removed from the proposal:** anything the plugin took out, such as a destination, a web address or an email address the model wrote.
   - **Problems to fix before publishing**, checked exactly like a flow you build by hand.
   - **Preview with sample data:** the payload the flow would build from made-up data. Nothing is sent.
4. Give it a name, or leave it empty to use the trigger's name, and press **Create draft flow**. The flow is created switched off and unpublished, with an empty destination, and opens in the editor.
5. Enter the destination, check the payload, preview it, then publish and enable it yourself.

**Ask again** discards the proposal; nothing is kept.

## Format one field with AI

1. Open a flow and save any changes first: the assistant works on the saved draft.
2. On **Payload**, press **Edit** on a field, then **Ask AI to format this field**.
3. Describe the format, for example: *Remove spaces at both ends and write it in capitals.*
4. The review lists each proposed step with all its settings, the type the field takes and sends, and a preview on made-up data.
5. **Use these steps and save the draft** puts the steps on that field and saves the draft at once. If someone saved the flow after the proposal was made, it is refused and their change is kept: close the panel, reload the flow and ask again.

## What is sent to the AI provider

Only when an administrator presses **Propose**, the plugin calls the provider set up in Connectors through the WordPress AI Client: once, and a second time if the first reply was not in the expected format (see *Limits*). Each call contains:

- the request text the administrator typed, **exactly as typed**;
- a description of the plugin's triggers, fields, conditions and formatting steps, with made-up examples;
- for an existing flow, its setup without the destination address, headers, query values and authentication, and with any web address or email address replaced by `[withheld]`. Other text typed into the flow's payload is sent as it is.

The plugin adds nothing else: it does not look up orders, users, comments, posts, delivery contents, stored credentials, the site address or user accounts for the prompt.

**Do not type personal data or secrets into the request or into payload text.** Whatever you type in the request box, and any text typed into a payload that is not a web or email address, reaches the provider. Keep secrets in **Credentials**, which is never sent.

## What is kept

One row per proposal in the AI request log: who asked, when, the kind of request, the flow if any, the outcome, the provider and model, and the token counts. **Never the request text or the reply.** Rows are removed after the retention period under **Settings** (30 days by default), and with all plugin data on uninstall if that is turned on.

## Limits

- 10 proposals per administrator per hour. The 11th says to try again later.
- If a reply is not in the expected format, the plugin asks once more; if it still is not, the panel says the answer could not be used. So one proposal can make two provider calls, and **the provider may charge for both**. The hourly limit counts proposals; the token counts in the log add up both calls.
- Each call is limited to 4,000 output tokens and a 60-second timeout.

## What the model cannot do

The model gets no tools, so it cannot call anything. Its reply is treated as untrusted data:

- a destination, headers, query values or authentication in the reply are removed;
- web addresses and email addresses anywhere in the reply are removed, each listed under *Removed from the proposal*;
- the proposal is checked like hand-built input; unknown triggers, fields or steps are listed as problems, and text that looks like code stays plain text;
- a reply that is too large, too deeply nested or of the wrong shape is refused.

Instructions written into a request, a flow's payload text or the plugin's descriptions cannot break out of their place in the prompt, and nothing the model writes is ever run.

## Turn it off

Untick the switch under **Status → AI assistant**, or remove the provider in **Settings › Connectors**. The buttons disappear at once; flows created with the assistant are ordinary flows and keep working.

## Troubleshooting

| You see | Meaning |
|---|---|
| No **Create with AI** button | The assistant is not on, WordPress is older than 7.0, no provider is connected, AI is off for the site, or you are not an administrator. The Status card says which |
| *You have asked the AI assistant 10 times in the last hour* | The hourly limit. Wait, or build the flow by hand |
| *The AI provider's answer could not be used* | The model replied in the wrong form twice. Try again, or describe it differently |
| *The AI provider did not answer in time* / *The AI provider could not answer* | A provider problem; check it under Settings › Connectors. Manual editing still works |
| *This site does not allow AI requests right now* | The site, or another plugin, blocked AI requests |
| *This flow was changed somewhere else since you opened it* | Reload the flow, then ask again |
