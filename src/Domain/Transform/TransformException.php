<?php
/**
 * Transformer failure.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Transform;

use DomainException;

/**
 * A transformer's rejection of its options or input, carrying only a stable
 * `webhook_craft_*` code. Messages never contain values (ARCHITECTURE.md §8). The engine adds
 * the node path and transform index.
 */
final class TransformException extends DomainException {
}
