# ADR-0026: The WordPress triggers (checkpoint 4D)

- Status: **Accepted (D64: A, 2026-12-21, PR #36)**. It applies D53.
- Date: 2026-12-20
- Relates to:
  - ARCHITECTURE.md §6.1 (triggers), §6.2 (fields), §14.2 (samples), §17.2.
  - ADR-0003 (event capture), ADR-0016 (capture), ADR-0019 (preview and samples), ADR-0025 (the WooCommerce adapter).
  - `docs/PHASE_4_PLAN.md`, checkpoint 4D.

## Context

Checkpoint 4D adds three triggers next to `wp.post.published`: `wp.post.updated`, `wp.user.registered` and `wp.comment.approved`, with the user and comment fields of §6.2 and their samples. §17.2 asks that none of them fires twice for one change, and that revisions, autosaves, spam and trash never fire.

Three points in §6.1 are open or need care:
- WordPress saves a post in several steps, and the block editor can save twice (the post, then legacy meta boxes).
- §6.1 names `comment_post` for a comment approved on creation. That hook fires only for the comment form (`wp_new_comment()`), not for comments created through the REST API, by an import or by plugins.
- WordPress stores more than visitor comments in the comments table: pingbacks, and WooCommerce order notes and product reviews. Order notes are created approved.

## Decision

All three follow ADR-0016: the hook only builds a small event naming the record, and the existing dispatcher writes a frozen delivery per matching flow. Nothing is sent from the hook.

### `wp.post.updated`

- **Hook:** `post_updated`, with the post before and after the save. `save_post` is not used, so one save never fires through two hooks.
- **A real update:** the save changed one of the post's own fields, ignoring the modified time. A save without a change does not fire, and neither does a metadata-only save (the block editor's second save for meta boxes).
- **Never:** revisions, autosaves (also an autosave written to the author's own draft), attachments, the first save of a new post (from `auto-draft`), and moves into or out of the trash.
- **Once per post in a request:** the first changing save is the update; later saves of the same post in that request, such as a plugin adjusting it, do not fire again.
- **Options:**
  - `post_types`, default `["post"]`, as for `wp.post.published`.
  - `statuses`, default `["publish"]`. The post's status before and after the update must both be selected. So by default only edits of published posts fire, and publishing a draft does not: that is `wp.post.published`. A flow can select `draft` to also hear draft edits.
- **Event:** names the post, with `old_status`, `new_status` and `post_type`. The post fields are those of `wp.post.published`, read as saved by this update.

### `wp.user.registered`

- **Hook:** `user_register`. It fires for sign-up, users added in the admin or through the REST API, and customers created by WooCommerce. A later profile update does not fire.
- **Once per user:** the dedupe key is `user:<id>`, so a repeated hook queues nothing new.
- **Fields (`UserProvider`):** `user.id`, `user.display_name`, `user.first_name`, `user.last_name`, `user.email`, `user.roles` (role slugs) and `user.registered_at` (UTC).
  - A first or last name that is empty or not yet written is missing. It follows the flow's missing-value policy (§6.1: metadata may not be written yet).
  - Everything but the roles and the registration time is personal data, including the ID, as `post.author_id` already is.
  - Nothing else is read: no password or hash, activation key, session token, capabilities or other user metadata.

### `wp.comment.approved`

- **Hooks:**
  - `wp_insert_comment`, for a comment approved as it is created. This differs from §6.1's `comment_post`: `wp_insert_comment` fires for every new comment, including the comment form, the REST API, imports and plugins. With `comment_post`, a comment an administrator posts through the REST API would never fire.
  - `transition_comment_status`, for a later approval from pending, spam or trash.
- **Never:** a comment held for moderation, marked as spam or trashed; approving a comment that is already approved; editing one.
- **Once per approval:** a comment fires once per request, and only while it is approved. Approving it again in a later request, after unapproving it, is a new approval.
- **Option `comment_types`:** default `["comment"]`. Pingbacks, trackbacks, WooCommerce product reviews (`review`) and order notes (`order_note`) fire only when selected. Without this, every WooCommerce order note, which WooCommerce creates approved, would fire as a comment approval and could carry order details.
- **Event:** names the comment and its post, so the comment and post fields are both available. It carries `new_status` (`approved`), `old_status` for a later approval, and `comment_type`.
- **Fields (`CommentProvider`):** `comment.id`, `comment.post_id`, `comment.type`, `comment.author_name`, `comment.content` (the stored text, unfiltered), `comment.date` (UTC) and `comment.status`.
  - `comment.type` is added to §6.2's list. It is needed to tell a review from a comment in the payload.
  - The author's name and the content are personal data. The author's IP address and browser are never read. The author's email is never a field; it is read only to identify a guest author as the data subject of the delivery (amended by D68, ADR-0028).

### Samples (ADR-0019, §14.2)

- **Synthetic:** `synthetic.user.basic`, and `synthetic.comment.basic` on the synthetic post of `synthetic.post.basic`. `wp.post.updated` uses the existing synthetic post.
- **Real records:** the samples list offers recent records the user may use, by ID only for users and comments. Previews and test sends check the same permissions:

  | Record | Capability | Sample of |
  |---|---|---|
  | Post | `read_post` for that post | `wp.post.published`, `wp.post.updated` (published posts only) |
  | User | `edit_user` for that user | `wp.user.registered` |
  | Comment | `edit_comment` for that comment | `wp.comment.approved` (approved comments only) |

- **Personal values:** they stay withheld unless revealed with `webhook_craft_view_sensitive`, as for posts and orders.

### Tests

`tests/Integration/WordPressTriggersTest.php`, in the general integration suite (WordPress 6.6 and latest), covers:
- each trigger's firing and non-firing cases above;
- once-only behaviour within a request and across requests;
- options;
- providers, including missing names and deleted records;
- samples.

## Consequences

- **What changes for users:** the editor's trigger list gains three triggers, with their fields and samples. The admin needed no change, because samples and options are generic.
- **What is out of scope:**
  - user and comment metadata, which needs an allow list (§6.2);
  - a "user updated" or "comment posted" trigger;
  - multisite user events (`wpmu_new_user`).
- **What is a risk:** a plugin that changes a post through direct SQL, without `wp_update_post`, does not fire `wp.post.updated`. That is the same as for every WordPress hook.

## Decision (D64: A)

The product owner chose A on 2026-12-21. The options were:

- **A (chosen):** accept as proposed, including the `wp_insert_comment` hook in place of §6.1's `comment_post`, the default `publish` status selection for updates, and the default `comment` type selection.
- **B:** use `comment_post` as §6.1 says, so comments created through the REST API or by plugins do not fire.
- **C:** fire `wp.post.updated` for every status by default (draft edits included), and `wp.comment.approved` for every comment type.
