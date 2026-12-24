<?php
/**
 * Credential repository.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Credential\CredentialRules;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;

/**
 * The credential vault (ARCHITECTURE.md §10, §12; ADR-0015).
 *
 * - Secrets are validated per type, stored only encrypted (`credential:<uuid>:secret`) and
 *   returned only by secret(), for the transport. Records and lists never carry them.
 * - The type and public configuration never change: a different header or type is a new
 *   credential, because queued request plans already depend on them. Rotating the secret is
 *   allowed, and queued retries intentionally use the rotated secret.
 * - Revoking is permanent and blocks use; the row stays for history.
 */
final class CredentialRepository {
	/**
	 * Seconds a create waits for another create of this site to finish.
	 */
	public const NAME_LOCK_WAIT = 3;

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb  Database.
	 * @param Vault          $vault Vault.
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly Vault $vault,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Stores a new credential.
	 *
	 * @param string               $name          Name.
	 * @param CredentialType       $type          Type.
	 * @param array<string, mixed> $public_config Public configuration.
	 * @param array<string, mixed> $secret        Secret members.
	 * @param int                  $user_id       Acting user.
	 * @throws PersistenceException When a part is invalid, an active credential already has the
	 *                              name (`webhook_craft_credential_name_taken`), another create
	 *                              holds the name lock too long (`webhook_craft_credential_busy`)
	 *                              or the insert fails.
	 */
	public function create( string $name, CredentialType $type, array $public_config, array $secret, int $user_id ): CredentialRecord {
		$name = RecordName::normalize( $name );
		self::check( CredentialRules::public_config_error( $type, $public_config ) );
		self::check( CredentialRules::secret_error( $type, $secret ) );

		$wpdb = $this->wpdb;
		// Flows pick credentials by name, so two active credentials may not share one: the
		// wrong one could be revoked or chosen. A revoked credential's name may be used again.
		// Creates take one session lock in turn, and the insert itself checks the name and that
		// this session still holds the lock, so two creates with the same name cannot both pass.
		$lock = $this->name_lock();
		if ( '1' !== Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::NAME_LOCK_WAIT ) ) ) ) {
			throw new PersistenceException( 'webhook_craft_credential_busy' );
		}

		try {
			return $this->insert_locked( $name, $type, $public_config, $secret, $user_id, $lock );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * The session lock name that serializes credential creates for this database and table
	 * prefix (at most 64 characters).
	 *
	 * @throws PersistenceException When the query fails.
	 */
	public function name_lock(): string {
		$wpdb = $this->wpdb;
		$name = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT('webhook_craft_credname_', LEFT(SHA2(CONCAT(DATABASE(), '.', %s), 256), 32))", $wpdb->prefix ) ) );
		if ( ! is_string( $name ) || '' === $name ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return $name;
	}

	/**
	 * Stores the credential if this session still holds the name lock and no active credential
	 * has the name, both checked by the insert itself. wpdb reconnects and replays a statement
	 * after the server went away, and the new session holds no lock: then nothing is stored.
	 *
	 * @param string               $name          Normalized name.
	 * @param CredentialType       $type          Type.
	 * @param array<string, mixed> $public_config Public configuration.
	 * @param array<string, mixed> $secret        Secret members.
	 * @param int                  $user_id       Acting user.
	 * @param string               $lock          Name lock this session took.
	 * @throws PersistenceException When the name is taken, the lock was lost or the insert fails.
	 */
	private function insert_locked( string $name, CredentialType $type, array $public_config, array $secret, int $user_id, string $lock ): CredentialRecord {
		$wpdb   = $this->wpdb;
		$uuid   = wp_generate_uuid4();
		$now    = $this->now();
		$public = array();
		foreach ( $public_config as $member => $value ) {
			$public[ (string) $member ] = (string) $value;
		}

		$inserted = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'INSERT INTO %i (uuid, name, type, public_config_json, secret_cipher, key_version, created_by, created_at, updated_at) SELECT %s, %s, %s, %s, %s, %s, %d, %s, %s FROM DUAL WHERE IS_USED_LOCK(%s) = CONNECTION_ID() AND NOT EXISTS (SELECT 1 FROM %i WHERE name = %s AND revoked_at IS NULL)',
					$this->table(),
					$uuid,
					$name,
					$type->value,
					(string) wp_json_encode( (object) $public ),
					$this->vault->encrypt( (string) wp_json_encode( $secret ), self::context( $uuid ) ),
					(string) $this->vault->current_key_id(),
					$user_id,
					$now,
					$now,
					$lock,
					$this->table(),
					$name
				)
			)
		);

		if ( 0 === $inserted ) {
			// Nothing stored: the name is taken, or this session no longer holds the lock.
			$taken = Database::count(
				$wpdb,
				$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name = %s AND revoked_at IS NULL', $this->table(), $name ) )
			);
			throw new PersistenceException( $taken > 0 ? 'webhook_craft_credential_name_taken' : 'webhook_craft_database_error' );
		}
		if ( 1 !== $inserted || $wpdb->insert_id < 1 ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		// Built from the written values: a read after the insert could fail although the
		// credential exists (ADR-0019 §5).
		return new CredentialRecord( (int) $wpdb->insert_id, $uuid, $name, $type, $public, $now, $now, null );
	}

	/**
	 * A credential, active or revoked.
	 *
	 * @param int $id Credential ID.
	 * @throws PersistenceException When the read fails or the record is unreadable.
	 */
	public function find( int $id ): ?CredentialRecord {
		$wpdb = $this->wpdb;

		return self::record( Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, name, type, public_config_json, created_at, updated_at, revoked_at FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A ) ) );
	}

	/**
	 * A credential by UUID, as flow definitions reference it.
	 *
	 * @param string $uuid UUID.
	 * @throws PersistenceException When the read fails or the record is unreadable.
	 */
	public function find_by_uuid( string $uuid ): ?CredentialRecord {
		$wpdb = $this->wpdb;

		return self::record( Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, name, type, public_config_json, created_at, updated_at, revoked_at FROM %i WHERE uuid = %s', $this->table(), $uuid ), ARRAY_A ) ) );
	}

	/**
	 * One page of credentials, newest first, and how many match. Records carry no secret.
	 *
	 * @param string $status   `active`, `revoked` or `all`.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Credentials per page, 1 to 100.
	 * @return array{0: list<CredentialRecord>, 1: int}
	 * @throws PersistenceException When the arguments are out of range, a read fails or a
	 *                              record is unreadable.
	 */
	public function page( string $status, int $page, int $per_page ): array {
		if ( $page < 1 || $per_page < 1 || $per_page > FlowRepository::MAX_PAGE_SIZE || ! in_array( $status, array( 'active', 'revoked', 'all' ), true ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_page' );
		}

		$wpdb  = $this->wpdb;
		$state = 'all' === $status ? -1 : ( 'revoked' === $status ? 1 : 0 );
		$total = Database::count(
			$wpdb,
			$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ( %d = -1 OR ( revoked_at IS NOT NULL ) = %d )', $this->table(), $state, $state ) )
		);
		$rows  = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, uuid, name, type, public_config_json, created_at, updated_at, revoked_at FROM %i WHERE ( %d = -1 OR ( revoked_at IS NOT NULL ) = %d ) ORDER BY id DESC LIMIT %d OFFSET %d',
					$this->table(),
					$state,
					$state,
					$per_page,
					( $page - 1 ) * $per_page
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$records = array();
		foreach ( $rows as $row ) {
			$record = self::record( $row );
			if ( null !== $record ) {
				$records[] = $record;
			}
		}

		return array( $records, $total );
	}

	/**
	 * Replaces the secret of an active credential.
	 *
	 * @param int                  $id     Credential ID.
	 * @param array<string, mixed> $secret New secret members.
	 * @throws PersistenceException When it is missing, revoked or the secret is invalid, or a
	 *                              query fails (`webhook_craft_database_error`).
	 */
	public function rotate_secret( int $id, array $secret ): CredentialRecord {
		$credential = $this->require_active( $id );
		self::check( CredentialRules::secret_error( $credential->type, $secret ) );

		$wpdb    = $this->wpdb;
		$now     = $this->now();
		$updated = $wpdb->query(
			(string) $wpdb->prepare(
				'UPDATE %i SET secret_cipher = %s, key_version = %s, updated_at = %s WHERE id = %d AND revoked_at IS NULL',
				$this->table(),
				$this->vault->encrypt( (string) wp_json_encode( $secret ), self::context( $credential->uuid ) ),
				(string) $this->vault->current_key_id(),
				$now,
				$credential->id
			)
		);

		if ( 1 !== Database::rows( $wpdb, $updated ) ) {
			// No row changed: it was revoked in the meantime (or deleted).
			$this->require_active( $id );

			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return new CredentialRecord( $credential->id, $credential->uuid, $credential->name, $credential->type, $credential->public_config, $credential->created_at, $now, null );
	}

	/**
	 * Revokes a credential permanently. Revoking a revoked credential succeeds and keeps the
	 * first revocation time. The returned record is always revoked.
	 *
	 * @param int $id Credential ID.
	 * @throws PersistenceException When it is missing, or a query fails or does not take effect
	 *                              (`webhook_craft_database_error`).
	 */
	public function revoke( int $id ): CredentialRecord {
		$credential = $this->require( $id );
		$wpdb       = $this->wpdb;

		Database::rows( $wpdb, $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET revoked_at = %s, updated_at = %s WHERE id = %d AND revoked_at IS NULL', $this->table(), $this->now(), $this->now(), $credential->id ) ) );

		$revoked = $this->require( $id );
		if ( $revoked->is_active() ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return $revoked;
	}

	/**
	 * The decrypted secret of an active credential, for the transport only.
	 *
	 * @param CredentialRecord $credential Credential.
	 * @return array<string, string>
	 * @throws PersistenceException When it is missing, revoked or unreadable, or the read fails.
	 */
	public function secret( CredentialRecord $credential ): array {
		$wpdb   = $this->wpdb;
		$cipher = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT secret_cipher FROM %i WHERE id = %d AND revoked_at IS NULL', $this->table(), $credential->id ) ) );

		if ( ! is_string( $cipher ) ) {
			throw new PersistenceException( 'webhook_craft_credential_revoked' );
		}

		$secret = json_decode( $this->vault->decrypt( $cipher, self::context( $credential->uuid ) ), true );
		if ( ! is_array( $secret ) || null !== CredentialRules::secret_error( $credential->type, $secret ) ) {
			throw new PersistenceException( 'webhook_craft_credential_corrupt' );
		}

		$strings = array();
		foreach ( $secret as $member => $value ) {
			$strings[ (string) $member ] = (string) $value;
		}

		return $strings;
	}

	/**
	 * Encryption context of a credential's secret.
	 *
	 * @param string $uuid Credential UUID.
	 */
	public static function context( string $uuid ): string {
		return 'credential:' . $uuid . ':secret';
	}

	/**
	 * Throws a validation code.
	 *
	 * @param string|null $error Code, or null when valid.
	 * @throws PersistenceException When there is a code.
	 */
	private static function check( ?string $error ): void {
		if ( null !== $error ) {
			PersistenceException::raise( $error );
		}
	}

	/**
	 * An active credential that must exist.
	 *
	 * @param int $id Credential ID.
	 * @throws PersistenceException When it is missing or revoked.
	 */
	private function require_active( int $id ): CredentialRecord {
		$credential = $this->require( $id );
		if ( ! $credential->is_active() ) {
			throw new PersistenceException( 'webhook_craft_credential_revoked' );
		}

		return $credential;
	}

	/**
	 * A credential that must exist.
	 *
	 * @param int $id Credential ID.
	 * @throws PersistenceException When it does not.
	 */
	private function require( int $id ): CredentialRecord {
		$credential = $this->find( $id );
		if ( null === $credential ) {
			throw new PersistenceException( 'webhook_craft_credential_not_found' );
		}

		return $credential;
	}

	/**
	 * A record from a row.
	 *
	 * @param mixed $row Row, or null.
	 * @throws PersistenceException When the stored type or configuration is unreadable.
	 */
	private static function record( mixed $row ): ?CredentialRecord {
		if ( ! is_array( $row ) ) {
			return null;
		}

		$type   = CredentialType::tryFrom( (string) $row['type'] );
		$config = json_decode( (string) $row['public_config_json'], true );
		if ( null === $type || ! is_array( $config ) || null !== CredentialRules::public_config_error( $type, $config ) ) {
			throw new PersistenceException( 'webhook_craft_credential_corrupt' );
		}

		$public = array();
		foreach ( $config as $member => $value ) {
			$public[ (string) $member ] = (string) $value;
		}

		return new CredentialRecord(
			(int) $row['id'],
			(string) $row['uuid'],
			(string) $row['name'],
			$type,
			$public,
			(string) $row['created_at'],
			(string) $row['updated_at'],
			null === $row['revoked_at'] ? null : (string) $row['revoked_at']
		);
	}

	/**
	 * The table name.
	 */
	private function table(): string {
		return $this->wpdb->prefix . Schema::CREDENTIALS;
	}

	/**
	 * Current UTC time as a DATETIME string.
	 */
	private function now(): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
