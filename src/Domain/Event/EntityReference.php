<?php
/**
 * Source entity reference.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Event;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Registry\StableId;

/**
 * Identifies a source record (e.g. `post` 123, `order` 1042) without carrying the record.
 * No serialized WordPress or WooCommerce objects ever enter an event (ARCHITECTURE.md §5).
 */
final class EntityReference {

	/**
	 * Constructor.
	 *
	 * @param string $type Entity type, single-segment ID such as `post` or `order`.
	 * @param int    $id   Positive source ID.
	 * @throws InvalidArgumentException When invalid.
	 */
	public function __construct(
		public readonly string $type,
		public readonly int $id
	) {
		if ( ! StableId::is_simple( $type ) || $id < 1 ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_entity_reference' );
		}
	}
}
