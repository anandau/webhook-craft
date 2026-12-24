# Agent access

Webhook Craft can offer a set of tools to AI agents and other programs that sign in as a user of your site. An agent can use them to learn what the plugin can do, check and preview a flow with made-up data, read how your flows are built, prepare a draft for you to review, and explain why a delivery failed.

These tools can never send a webhook, publish or enable a flow, set or change a destination, replay a delivery, or read a credential. A person always reviews and publishes.

Everything here is **off by default**. A site that never turns it on offers nothing to agents.

Design records: ADR-0029 (discovery tools), ADR-0030 (read, draft and log tools) and ADR-0031 (MCP).

## What you need

- **WordPress 6.9 or later.** The tools use the WordPress Abilities API, which WordPress 6.9 added. On earlier versions the switches are kept but no tool exists, the Agent access card says so, and everything else works as usual.
- **A user with the right capability.** By default only administrators have the plugin's capabilities. The discovery, read-flow and draft tools need *manage flows* (`webhook_craft_manage_flows`); the delivery-log tools need *view logs* (`webhook_craft_view_logs`). To let another role use them, grant that capability with a role-editor plugin. Give an agent its own user where you can, so its activity is easy to tell apart and to revoke.
- **For MCP clients only:** the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, installed and active. Webhook Craft does not ship or require it.

## Set it up

1. Go to **Webhook Craft → Status → Agent access** and turn on only the groups you need:

   | Switch | What it turns on | Who can use it |
   |---|---|---|
   | Discovery and synthetic preview tools | List triggers, fields and transformers; check a flow definition; run a transformer chain on a value the agent supplies; preview a flow with the plugin's made-up samples | Users who can manage flows |
   | Read flows | List flows and read how each is built, without its destination | Users who can manage flows |
   | Write drafts | Create a new flow as a disabled draft, or change a flow's draft | Users who can manage flows |
   | Delivery logs | List deliveries and explain why one failed, from codes only | Users who can view logs |
   | Also offer to MCP clients | Offers the discovery, read-flow and delivery-log tools that are on to MCP clients too. Never the draft tools. It turns no tool on by itself | — |

   Each switch is independent: turning one on turns on nothing else.

   Before turning on *Read flows*, check that no flow has a secret or personal data typed into its payload or conditions: agents see that text. Secrets belong under **Credentials** (see [what the tools return](#the-tools-and-what-each-cannot-do)).
2. Choose **Save agent access**. Saving changes a local setting only; it sends nothing.
3. Give the agent a way to sign in (below).

## Sign in with an application password

Agents and MCP clients sign in with a WordPress **application password**, never with your normal password.

1. Go to **Users → Profile** for the user the agent will act as (ideally a user created for it).
2. Under **Application Passwords**, enter a name such as *Flow assistant* and choose **Add New Application Password**.
3. Copy the password shown. WordPress shows it once.
4. Give the agent the site address, the user name and that password. The agent sends them as HTTP Basic authentication on each request.

Application passwords **need HTTPS**: WordPress turns them off on sites served over plain HTTP, except on a site marked as a local development environment. Use them only over HTTPS, so the password never crosses the network in plain text.

### Where the agent connects

- **REST:** the Abilities API routes, under `/wp-json/wp-abilities/v1/`. Each tool is `webhook-craft/<tool>`, run at `/wp-json/wp-abilities/v1/abilities/webhook-craft/<tool>/run`. The read-only tools use `GET`, with the input in the `input` query parameter; the draft tools use `POST`, with `{"input": {…}}` as the JSON body.
- **MCP:** the MCP Adapter's default server, at `/wp-json/mcp/mcp-adapter-default-server`. Connect your MCP client as the MCP Adapter's documentation describes. The client finds the Webhook Craft tools with the adapter's *discover abilities* tool and runs them with its *execute ability* tool. Only the tools whose group is on and whose group MCP may have are listed.

## Revoke access

Any one of these stops an agent at once, from its next call:

- **Revoke its application password:** **Users → Profile → Application Passwords → Revoke**. The agent can no longer sign in at all.
- **Turn a switch off:** the tools of that group no longer exist, for REST and MCP alike.
- **Turn off *Also offer to MCP clients*:** MCP clients see no Webhook Craft tool; REST access is unchanged.
- **Remove the capability** from the agent's user or role.

Nothing an agent did needs undoing beyond drafts it wrote: a draft never changes what a live flow sends until a person publishes it. Discard an unwanted draft in the flow editor.

## Limits and the activity log

- **60 calls a minute per user**, across REST and MCP together. The 61st call in a minute is refused with `webhook_craft_agent_rate_limited`; the next minute allows calls again. A call refused before the tool runs uses no quota.
- **Every call is recorded** in an activity log: the user, the tool, the time, the outcome code and the flow or delivery it concerned. Never its input or answer. A call refused by WordPress for invalid input, before the plugin's code runs, is not recorded. Records are deleted with the retention period you set for deliveries.
- The **Health** card on the Status screen shows the agent tool calls of the last 24 hours and how many were refused.

## The tools, and what each cannot do

No tool sends a request. What the tools return:

- **Always withheld:** flow destinations (address, headers, query and credential; only the method, body format, timeout and authentication type are shown), stored credentials, delivery requests and responses, and the customer a delivery concerned. Any text that looks like a web address or an email address comes back as `[withheld]`.
- **Shown:** the discovery tools work only with the plugin's made-up samples and the values the agent sends. The read-flow tools return your real flow names and the text typed into a flow's payload and conditions, except text holding a web address or an email address (decision D85). The delivery-log tools return states, times and codes.

So **never type a secret or personal data into a payload or condition**. An agent with *Read flows* on can see it. Store API keys and tokens under **Credentials**, where no tool can read them.

| Tool | Group | What it does | What it cannot do |
|---|---|---|---|
| `list-triggers` | Discovery | Lists the events a flow can start from | Read any order, post, user or comment |
| `list-providers` | Discovery | Lists the data a trigger offers, such as the order or the post, with how many fields each has | Read any record |
| `get-field-schema` | Discovery | Describes the fields of a trigger, with their types and whether they hold personal data | Read a field's value from your site |
| `list-transformers` | Discovery | Lists the transformers | Run anything |
| `get-transformer-schema` | Discovery | Describes one transformer's options and types | Run anything |
| `validate-flow` | Discovery | Checks a flow definition the agent supplies and lists its problems | Save, publish or send it |
| `transform-data` | Discovery | Runs a transformer chain on a value the agent supplies | Read site data; return a result that holds a web address or an email address |
| `preview-payload` | Discovery | Previews a flow with the plugin's made-up samples | Use a real order, post, user or comment; send |
| `list-flows` | Read flows | Lists flows: name, enabled, draft, trigger, revision, times | Show destinations, credentials or deliveries |
| `get-flow` | Read flows | Shows one flow's definition and its problems | Show its destination address, headers, query or credential; show typed text that holds a web address or an email address |
| `create-draft-flow` | Write drafts | Creates a new flow, disabled and unpublished, with an optional draft | Set a destination, publish, enable or send. Never offered to MCP |
| `update-draft-flow` | Write drafts | Changes a flow's draft or name, with the lock version it read | Change the destination, the published revision or the enabled state. Never offered to MCP |
| `get-delivery-logs` | Delivery logs | Lists deliveries: state, attempts, last HTTP status and error code, times | Show a request, response, address, header or the customer it concerned |
| `diagnose-delivery` | Delivery logs | Explains one delivery from its attempts and codes | Replay, cancel or reveal it |

## When something is refused

A refused call returns a stable code. Over REST it is the error's `code`; over MCP, which passes on only the message, the message names the code, as in *The Webhook Craft agent tool could not complete the request (webhook_craft_flow_not_found).*

| Code | Meaning |
|---|---|
| `rest_ability_not_found` (REST), *not found* (MCP) | The tool's group is off, MCP is off for it, or it is a draft tool asked for over MCP |
| `rest_ability_cannot_execute`, `ability_invalid_permissions` | The user is not signed in or lacks the capability |
| `ability_invalid_input` | The input does not match the tool's schema |
| `webhook_craft_agent_rate_limited` | More than 60 calls in this minute |
| `webhook_craft_flow_not_found`, `webhook_craft_delivery_not_found` | No such flow or delivery |
| `webhook_craft_flow_conflict` | The flow changed since the agent read it; read it again |
| `webhook_craft_definition_unreadable` | The JSON text is not readable, too large or too deeply nested |

## Instructions hidden in your data

Flow names, typed payload text and delivery error text can contain anything, including text written to look like instructions to an AI. The tools return such text as data only. Nothing a tool returns can make it, or another tool, publish, enable, send or change a destination: those actions do not exist for agents. The tests check this through REST and MCP (`AgentHostileInputTest`, `McpChannelTest`).
