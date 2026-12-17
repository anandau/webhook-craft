<?php
/**
 * Vault key rotation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;

/**
 * Re-encrypts stored records with the current master key (decision D13, ADR-0015).
 *
 * Rotation: configure the new key as `WEBHOOK_CRAFT_MASTER_KEY` and the old one as
 * `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS`, run batches until nothing is pending, then remove the
 * previous key.
 *
 * - Bounded: each call reseals at most `$limit` records per column, in ID order. A record
 *   that no configured key can decrypt is left unchanged and counted as failed; callers stop
 *   when a batch reseals nothing, so such records never cause an endless loop.
 * - Fenced: a record is replaced only if its ciphertext is still the one that was read, so a
 *   concurrent write is never overwritten. Content, checksums and lock versions are unchanged.
 */
final class VaultRotation {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb  Database.
	 * @param Vault $vault Vault.
	 */
	public function __construct( private readonly \wpdb $wpdb, private readonly Vault $vault ) {
	}

	/**
	 * Records not yet on the current key, per column. Null when no current key is ready.
	 *
	 * @return array<string, int>|null
	 */
	public function pending(): ?array {
		$id = $this->vault->current_key_id();
		if ( null === $id ) {
			return null;
		}

		$wpdb    = $this->wpdb;
		$like    = $wpdb->esc_like( Vault::key_prefix( $id ) ) . '%';
		$pending = array();

		foreach ( self::columns() as $name => [ $table, $column ] ) {
			$pending[ $name ] = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i IS NOT NULL AND %i NOT LIKE %s', $wpdb->prefix . $table, $column, $column, $like )
			);
		}

		return $pending;
	}

	/**
	 * Reseals up to `$limit` records per column.
	 *
	 * @param int $limit Records per column, 1–500.
	 * @return array{resealed: int, failed: int}
	 * @throws VaultException When no current key is ready.
	 */
	public function reseal_batch( int $limit ): array {
		$id = $this->vault->current_key_id();
		if ( null === $id ) {
			VaultException::raise( VaultException::UNAVAILABLE );
		}

		$limit  = max( 1, min( 500, $limit ) );
		$result = array(
			'resealed' => 0,
			'failed'   => 0,
		);

		foreach ( array_keys( self::columns() ) as $name ) {
			$counts              = $this->reseal_column( $name, Vault::key_prefix( $id ), $limit );
			$result['resealed'] += $counts['resealed'];
			$result['failed']   += $counts['failed'];
		}

		return $result;
	}

	/**
	 * Reseals one column's records.
	 *
	 * @param string $name   Column name from columns().
	 * @param string $prefix Current key prefix.
	 * @param int    $limit  Records.
	 * @return array{resealed: int, failed: int}
	 */
	private function reseal_column( string $name, string $prefix, int $limit ): array {
		$wpdb = $this->wpdb;
		$like = $wpdb->esc_like( $prefix ) . '%';
		$rows = match ( $name ) {
			'flow_drafts'          => $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, draft_cipher AS cipher FROM %i WHERE draft_cipher IS NOT NULL AND draft_cipher NOT LIKE %s ORDER BY id LIMIT %d', $wpdb->prefix . Schema::FLOWS, $like, $limit ), ARRAY_A ),
			'revision_definitions' => $wpdb->get_results( $wpdb->prepare( 'SELECT r.id, f.uuid, r.revision_no, r.definition_cipher AS cipher FROM %i r INNER JOIN %i f ON f.id = r.flow_id WHERE r.definition_cipher NOT LIKE %s ORDER BY r.id LIMIT %d', $wpdb->prefix . Schema::REVISIONS, $wpdb->prefix . Schema::FLOWS, $like, $limit ), ARRAY_A ),
			default                => $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, secret_cipher AS cipher FROM %i WHERE secret_cipher NOT LIKE %s ORDER BY id LIMIT %d', $wpdb->prefix . Schema::CREDENTIALS, $like, $limit ), ARRAY_A ),
		};

		$counts = array(
			'resealed' => 0,
			'failed'   => 0,
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$context = match ( $name ) {
				'flow_drafts'          => 'flow:' . $row['uuid'] . ':draft',
				'revision_definitions' => FlowRepository::revision_context( (string) $row['uuid'], (int) $row['revision_no'] ),
				default                => CredentialRepository::context( (string) $row['uuid'] ),
			};

			try {
				$resealed = $this->vault->reseal( (string) $row['cipher'], $context );
			} catch ( VaultException ) {
				++$counts['failed'];
				continue;
			}

			[ $table, $column ] = self::columns()[ $name ];
			$updated            = $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE id = %d AND %i = %s', $wpdb->prefix . $table, $column, $resealed, (int) $row['id'], $column, (string) $row['cipher'] ) );

			if ( 1 === $updated && Schema::CREDENTIALS === $table ) {
				$wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET key_version = %s WHERE id = %d', $wpdb->prefix . $table, (string) $this->vault->current_key_id(), (int) $row['id'] ) );
			}

			if ( 1 === $updated ) {
				++$counts['resealed'];
			}
		}

		return $counts;
	}

	/**
	 * Encrypted columns: name => [table, column].
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function columns(): array {
		return array(
			'flow_drafts'          => array( Schema::FLOWS, 'draft_cipher' ),
			'revision_definitions' => array( Schema::REVISIONS, 'definition_cipher' ),
			'credential_secrets'   => array( Schema::CREDENTIALS, 'secret_cipher' ),
		);
	}
}
