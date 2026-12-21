<?php
/**
 * Where a delivery comes from.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * The event and flow revision a delivery belongs to, and its deduplication hash.
 */
final class DeliverySource {

	/**
	 * Constructor.
	 *
	 * @param RevisionRecord $revision    The flow revision that produced it.
	 * @param string         $event_uuid  Event ID.
	 * @param string         $trigger_id  Trigger ID.
	 * @param string|null    $source_type Source record type, e.g. `post`.
	 * @param int|null       $source_id   Source record ID.
	 * @param string         $dedupe_hash 64 hex characters, unique per flow and event identity.
	 * @param string|null    $subject     Identity of the data subject (DataSubject), or null.
	 */
	public function __construct(
		public readonly RevisionRecord $revision,
		public readonly string $event_uuid,
		public readonly string $trigger_id,
		public readonly ?string $source_type,
		public readonly ?int $source_id,
		public readonly string $dedupe_hash,
		public readonly ?string $subject = null
	) {
	}
}
