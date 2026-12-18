<?php
/**
 * Credential row.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Credential\CredentialType;

/**
 * A credential's public metadata. The secret is never part of this record.
 */
final class CredentialRecord {

	/**
	 * Constructor.
	 *
	 * @param int                   $id            ID.
	 * @param string                $uuid          UUID; flow definitions reference it.
	 * @param string                $name          Name.
	 * @param CredentialType        $type          Type.
	 * @param array<string, string> $public_config Public configuration.
	 * @param string                $created_at    UTC `Y-m-d H:i:s`.
	 * @param string                $updated_at    UTC `Y-m-d H:i:s`.
	 * @param string|null           $revoked_at    UTC `Y-m-d H:i:s`, when revoked.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly string $name,
		public readonly CredentialType $type,
		public readonly array $public_config,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $revoked_at
	) {
	}

	/**
	 * Whether the credential may be used.
	 */
	public function is_active(): bool {
		return null === $this->revoked_at;
	}
}
