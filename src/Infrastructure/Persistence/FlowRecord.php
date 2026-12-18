<?php
/**
 * Flow row.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * A flow's metadata. The draft and definitions stay encrypted until explicitly loaded.
 */
final class FlowRecord {

	/**
	 * Constructor.
	 *
	 * @param int         $id                 ID.
	 * @param string      $uuid               UUID.
	 * @param string      $name               Name.
	 * @param bool        $enabled            Whether it dispatches events.
	 * @param int|null    $active_revision_id Published revision in use.
	 * @param bool        $has_draft          Whether a draft is stored.
	 * @param int         $lock_version       Optimistic lock version.
	 * @param string      $created_at         UTC `Y-m-d H:i:s`.
	 * @param string      $updated_at         UTC `Y-m-d H:i:s`.
	 * @param string|null $deleted_at         UTC `Y-m-d H:i:s`, when deleted.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly string $name,
		public readonly bool $enabled,
		public readonly ?int $active_revision_id,
		public readonly bool $has_draft,
		public readonly int $lock_version,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $deleted_at
	) {
	}
}
