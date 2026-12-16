<?php
/**
 * Resolution context.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * Event-wide context for field resolution (ARCHITECTURE.md §6.3).
 *
 * Holds the event and a memo of root field values already resolved for it, so every
 * matched flow, condition and payload node reuses one provider call per field. The memo
 * lives only as long as this object; it is never serialized or persisted.
 */
final class ResolutionContext {

	/**
	 * Resolved root fields by field ID.
	 *
	 * @var array<string, DataValue>
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param EventEnvelope $event Event being processed.
	 */
	public function __construct( public readonly EventEnvelope $event ) {
	}

	/**
	 * Memoized value of a root field, or null when it has not been resolved yet.
	 *
	 * @param string $field_id Field ID.
	 */
	public function remembered( string $field_id ): ?DataValue {
		return $this->memo[ $field_id ] ?? null;
	}

	/**
	 * Memoizes a resolved root field (resolver use only).
	 *
	 * @param string    $field_id Field ID.
	 * @param DataValue $value    Resolved value, possibly the missing sentinel.
	 */
	public function remember( string $field_id, DataValue $value ): void {
		$this->memo[ $field_id ] = $value;
	}

	/**
	 * Number of memoized fields.
	 */
	public function remembered_count(): int {
		return count( $this->memo );
	}
}
