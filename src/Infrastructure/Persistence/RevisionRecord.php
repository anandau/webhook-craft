<?php
/**
 * Flow revision row.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * An immutable published revision. The definition stays encrypted until loaded.
 */
final class RevisionRecord {

	/**
	 * Constructor.
	 *
	 * @param int    $id             ID.
	 * @param int    $flow_id        Flow ID.
	 * @param string $flow_uuid      Flow UUID, part of the encryption context.
	 * @param int    $revision_no    1-based number within the flow.
	 * @param string $trigger_id     Trigger ID of the definition.
	 * @param int    $schema_version AST schema version.
	 * @param string $created_at     UTC `Y-m-d H:i:s`.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $flow_id,
		public readonly string $flow_uuid,
		public readonly int $revision_no,
		public readonly string $trigger_id,
		public readonly int $schema_version,
		public readonly string $created_at
	) {
	}
}
