<?php
/**
 * A reply that does not fit the format.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use RuntimeException;

/**
 * A reply that ReplyReader cannot read. The message is one of ReplyReader's fixed reasons,
 * sent back to the model in the corrective retry; it never holds reply text.
 */
final class MalformedReply extends RuntimeException {
}
