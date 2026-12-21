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
 * `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS`, run batches until a batch reports `complete`, then
 * check pending(): the previous key may be removed only when every count is zero.
 *
 * - Bounded: each call reads at most `$limit` record IDs per column, then each record on its
 *   own, so memory stays bounded whatever the ciphertext sizes.
 * - Cursor-paged: each column resumes after the last ID the previous batch scanned, so a
 *   record no configured key can decrypt is counted as failed, stays pending, and never
 *   blocks the records after it.
 * - Fenced: a record is replaced only if its ciphertext is still, byte for byte, the one that
 *   was read (the cipher columns use a binary collation); otherwise it is counted as skipped.
 *   A credential's ciphertext and key ID change in the same statement, as do a delivery's
 *   data subject ciphertext and its keyed hash, re-hashed under the current key (ADR-0028):
 *   a subject erased meanwhile is never restored. Content, checksums and lock versions are
 *   unchanged.
 * - Fails closed: a failed query is `webhook_craft_database_error`, never a zero count.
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
	 * @throws PersistenceException When a count fails.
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
			$pending[ $name ] = Database::count(
				$wpdb,
				$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i IS NOT NULL AND %i NOT LIKE %s', $wpdb->prefix . $table, $column, $column, $like ) )
			);
		}

		return $pending;
	}

	/**
	 * Reseals up to `$limit` records per column, after the cursor of the previous batch.
	 *
	 * @param int               $limit  Records per column, 1–500.
	 * @param array<string,int> $cursor The previous batch's cursor; empty to start a scan.
	 * @return array{resealed: int, failed: int, skipped: int, cursor: array<string, int>, complete: bool}
	 * @throws VaultException       When no current key is ready.
	 * @throws PersistenceException When a query fails.
	 */
	public function reseal_batch( int $limit, array $cursor = array() ): array {
		$id = $this->vault->current_key_id();
		if ( null === $id ) {
			VaultException::raise( VaultException::UNAVAILABLE );
		}

		$limit  = max( 1, min( 500, $limit ) );
		$result = array(
			'resealed' => 0,
			'failed'   => 0,
			'skipped'  => 0,
			'cursor'   => array(),
			'complete' => true,
		);

		foreach ( array_keys( self::columns() ) as $name ) {
			$after = $cursor[ $name ] ?? 0;
			$ids   = $this->pending_ids( $name, Vault::key_prefix( $id ), $after, $limit );

			foreach ( $ids as $record_id ) {
				++$result[ $this->reseal_record( $name, $record_id, Vault::key_prefix( $id ) ) ];
				$after = $record_id;
			}

			$result['cursor'][ $name ] = $after;
			if ( count( $ids ) === $limit ) {
				$result['complete'] = false;
			}
		}

		return $result;
	}

	/**
	 * IDs of one column's records not on the current key, after a cursor.
	 *
	 * @param string $name   Column name from columns().
	 * @param string $prefix Current key prefix.
	 * @param int    $after  Last ID already scanned.
	 * @param int    $limit  Maximum IDs.
	 * @return list<int>
	 * @throws PersistenceException When the query fails.
	 */
	private function pending_ids( string $name, string $prefix, int $after, int $limit ): array {
		$wpdb               = $this->wpdb;
		[ $table, $column ] = self::columns()[ $name ];

		$ids = Database::read(
			$wpdb,
			$wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d AND %i IS NOT NULL AND %i NOT LIKE %s ORDER BY id LIMIT %d', $wpdb->prefix . $table, $after, $column, $column, $wpdb->esc_like( $prefix ) . '%', $limit ) )
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Reseals one record.
	 *
	 * @param string $name      Column name from columns().
	 * @param int    $record_id Record ID.
	 * @param string $prefix    Current key prefix.
	 * @return 'resealed'|'failed'|'skipped'
	 * @throws PersistenceException When a query fails.
	 */
	private function reseal_record( string $name, int $record_id, string $prefix ): string {
		$wpdb = $this->wpdb;
		$row  = Database::read(
			$wpdb,
			match ( $name ) {
				'flow_drafts'          => $wpdb->get_row( $wpdb->prepare( 'SELECT uuid, draft_cipher AS cipher FROM %i WHERE id = %d', $wpdb->prefix . Schema::FLOWS, $record_id ), ARRAY_A ),
				'revision_definitions' => $wpdb->get_row( $wpdb->prepare( 'SELECT f.uuid, r.revision_no, r.definition_cipher AS cipher FROM %i r INNER JOIN %i f ON f.id = r.flow_id WHERE r.id = %d', $wpdb->prefix . Schema::REVISIONS, $wpdb->prefix . Schema::FLOWS, $record_id ), ARRAY_A ),
				'delivery_requests'    => $wpdb->get_row( $wpdb->prepare( 'SELECT uuid, request_cipher AS cipher FROM %i WHERE id = %d', $wpdb->prefix . Schema::DELIVERIES, $record_id ), ARRAY_A ),
				'delivery_subjects'    => $wpdb->get_row( $wpdb->prepare( 'SELECT uuid, data_subject_cipher AS cipher FROM %i WHERE id = %d', $wpdb->prefix . Schema::DELIVERIES, $record_id ), ARRAY_A ),
				default                => $wpdb->get_row( $wpdb->prepare( 'SELECT uuid, secret_cipher AS cipher FROM %i WHERE id = %d', $wpdb->prefix . Schema::CREDENTIALS, $record_id ), ARRAY_A ),
			}
		);

		// Gone, cleared or already resealed since the IDs were read.
		if ( ! is_array( $row ) || ! is_string( $row['cipher'] ) || str_starts_with( $row['cipher'], $prefix ) ) {
			return 'skipped';
		}

		$context = match ( $name ) {
			'flow_drafts'          => 'flow:' . $row['uuid'] . ':draft',
			'revision_definitions' => FlowRepository::revision_context( (string) $row['uuid'], (int) $row['revision_no'] ),
			'delivery_requests'    => DeliveryRepository::request_context( (string) $row['uuid'] ),
			'delivery_subjects'    => DeliveryRepository::subject_context( (string) $row['uuid'] ),
			default                => CredentialRepository::context( (string) $row['uuid'] ),
		};

		$subject_ref = '';
		try {
			if ( 'delivery_subjects' === $name ) {
				$identity    = $this->vault->decrypt( $row['cipher'], $context );
				$resealed    = $this->vault->encrypt( $identity, $context );
				$subject_ref = $this->vault->subject_ref( $identity );
			} else {
				$resealed = $this->vault->reseal( $row['cipher'], $context );
			}
		} catch ( VaultException ) {
			return 'failed';
		}

		$updated = Database::rows(
			$wpdb,
			match ( $name ) {
				'flow_drafts'          => $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET draft_cipher = %s WHERE id = %d AND draft_cipher = %s', $wpdb->prefix . Schema::FLOWS, $resealed, $record_id, $row['cipher'] ) ),
				'revision_definitions' => $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET definition_cipher = %s WHERE id = %d AND definition_cipher = %s', $wpdb->prefix . Schema::REVISIONS, $resealed, $record_id, $row['cipher'] ) ),
				'delivery_requests'    => $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET request_cipher = %s WHERE id = %d AND request_cipher = %s', $wpdb->prefix . Schema::DELIVERIES, $resealed, $record_id, $row['cipher'] ) ),
				'delivery_subjects'    => $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET data_subject_cipher = %s, data_subject_ref = %s WHERE id = %d AND data_subject_cipher = %s', $wpdb->prefix . Schema::DELIVERIES, $resealed, $subject_ref, $record_id, $row['cipher'] ) ),
				default                => $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET secret_cipher = %s, key_version = %s WHERE id = %d AND secret_cipher = %s', $wpdb->prefix . Schema::CREDENTIALS, $resealed, (string) $this->vault->current_key_id(), $record_id, $row['cipher'] ) ),
			}
		);

		return 1 === $updated ? 'resealed' : 'skipped';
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
			'delivery_requests'    => array( Schema::DELIVERIES, 'request_cipher' ),
			'delivery_subjects'    => array( Schema::DELIVERIES, 'data_subject_cipher' ),
		);
	}
}
