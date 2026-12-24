<?php
/**
 * Credential repository integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Write-only secrets, rotation and revocation (§10, §12).
 */
final class CredentialRepositoryTest extends IntegrationTestCase {

	/**
	 * A basic secret.
	 *
	 * @param string $username Username.
	 * @param string $password Password.
	 * @return array<string, string>
	 */
	private static function basic( string $username, string $password ): array {
		return array(
			'username' => $username,
			'password' => $password,
		);
	}

	private const TOKEN = 'synthetic-token-7c2e';

	/**
	 * Repository under test.
	 *
	 * @var CredentialRepository
	 */
	private CredentialRepository $credentials;

	/**
	 * Vault.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	protected function setUp(): void {
		parent::setUp();

		$this->vault       = self::vault();
		$this->credentials = new CredentialRepository( self::wpdb(), $this->vault, new FixedClock() );
	}

	/**
	 * The failure code of a callback.
	 *
	 * @param callable $callback Callback expected to fail.
	 */
	private static function failure( callable $callback ): string {
		try {
			$callback();
		} catch ( PersistenceException $e ) {
			return $e->getMessage();
		}

		return 'no failure';
	}

	public function test_secrets_are_encrypted_at_rest_and_kept_out_of_records(): void {
		$credential = $this->credentials->create( 'Pabbly', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 );

		self::assertSame( CredentialType::BEARER, $credential->type );
		self::assertTrue( $credential->is_active() );
		self::assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( (array) $credential ) );
		self::assertSame( array( 'token' => self::TOKEN ), $this->credentials->secret( $credential ) );

		foreach ( array( 'secret_cipher', 'public_config_json', 'name' ) as $column ) {
			foreach ( self::column( Schema::CREDENTIALS, $column ) as $stored ) {
				self::assertStringNotContainsString( self::TOKEN, $stored, $column );
			}
		}

		self::assertSame( array( (string) $this->vault->current_key_id() ), self::column( Schema::CREDENTIALS, 'key_version' ) );
		self::assertSame( $credential->id, $this->credentials->find_by_uuid( $credential->uuid )?->id );
	}

	public function test_public_configuration_is_kept_and_invalid_parts_store_nothing(): void {
		$api = $this->credentials->create( 'Chatflow', CredentialType::API_KEY_HEADER, array( 'header' => 'X-Api-Key' ), array( 'value' => self::TOKEN ), 1 );
		self::assertSame( array( 'header' => 'X-Api-Key' ), $api->public_config );

		self::assertSame( 'webhook_craft_credential_header_reserved', self::failure( fn () => $this->credentials->create( 'x', CredentialType::API_KEY_HEADER, array( 'header' => 'Authorization' ), array( 'value' => 'v' ), 1 ) ) );
		self::assertSame( 'webhook_craft_credential_secret_invalid', self::failure( fn () => $this->credentials->create( 'x', CredentialType::BEARER, array(), array( 'token' => "a\r\nb" ), 1 ) ) );
		self::assertSame( 'webhook_craft_name_invalid', self::failure( fn () => $this->credentials->create( '', CredentialType::BEARER, array(), array( 'token' => 't' ), 1 ) ) );
		self::assertCount( 1, self::column( Schema::CREDENTIALS, 'id' ) );
	}

	public function test_an_active_name_cannot_be_used_twice(): void {
		$first = $this->credentials->create( 'Receiver bearer', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 );

		self::assertSame( 'webhook_craft_credential_name_taken', self::failure( fn () => $this->credentials->create( 'Receiver bearer', CredentialType::BASIC, array(), self::basic( 'u', 'p' ), 1 ) ) );
		self::assertCount( 1, self::column( Schema::CREDENTIALS, 'id' ), 'Nothing was stored for the second one.' );

		// Once revoked, the name is free again.
		$this->credentials->revoke( $first->id );
		$second = $this->credentials->create( 'Receiver bearer', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 );
		self::assertTrue( $second->is_active() );
	}

	public function test_a_create_waits_for_another_create_and_then_sees_its_name(): void {
		$lock  = $this->credentials->name_lock();
		$other = $this->connection();
		$table = self::wpdb()->prefix . Schema::CREDENTIALS;

		// Another request is in the middle of a create: it holds the lock.
		self::assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		$started = microtime( true );
		self::assertSame( 'webhook_craft_credential_busy', self::failure( fn () => $this->credentials->create( 'Shared', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 ) ) );
		self::assertGreaterThanOrEqual( CredentialRepository::NAME_LOCK_WAIT - 0.5, microtime( true ) - $started, 'It waited for the other create.' );
		self::assertCount( 0, self::column( Schema::CREDENTIALS, 'id' ), 'Nothing was stored while the other create held the lock.' );

		// The other create stores the same name and finishes; this one now sees the name taken.
		$other->query( (string) $other->prepare( "INSERT INTO %i (uuid, name, type, public_config_json, secret_cipher, key_version, created_by, created_at, updated_at) VALUES (%s, 'Shared', 'bearer', '{}', 'x', '1', 1, '2026-12-16 00:00:00', '2026-12-16 00:00:00')", $table, wp_generate_uuid4() ) );
		$other->query( (string) $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		self::assertSame( 'webhook_craft_credential_name_taken', self::failure( fn () => $this->credentials->create( 'Shared', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 ) ) );
		self::assertCount( 1, self::column( Schema::CREDENTIALS, 'id' ), 'One credential with the name: the other create\'s.' );

		// Every create releases the lock, whether it stored a credential or refused.
		$this->credentials->create( 'Unshared', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 );
		self::assertSame( '1', (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ) );
	}

	public function test_a_create_whose_session_is_replaced_stores_nothing(): void {
		// The server goes away just before the insert; wpdb reconnects and replays it. Another
		// create takes the released lock and stores the same name first.
		$connection         = $this->connection();
		$faulty             = new CredentialRepository( $connection, $this->vault, new FixedClock() );
		$competitor         = null;
		$connection->before = array(
			'/^INSERT INTO /' => function () use ( $connection, &$competitor ): void {
				$connection->reconnect();
				$competitor = $this->credentials->create( 'Shared', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 );
			},
		);

		self::assertSame( 'webhook_craft_credential_name_taken', self::failure( fn () => $faulty->create( 'Shared', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 ) ) );
		self::assertInstanceOf( CredentialRecord::class, $competitor );
		self::assertSame( array( $competitor->uuid ), self::column( Schema::CREDENTIALS, 'uuid' ), 'Only the competing create stored the name.' );

		// Without a competitor, the replayed insert on a session without the lock stores nothing.
		$connection         = $this->connection();
		$faulty             = new CredentialRepository( $connection, $this->vault, new FixedClock() );
		$connection->before = array( '/^INSERT INTO /' => array( $connection, 'reconnect' ) );

		self::assertSame( 'webhook_craft_database_error', self::failure( fn () => $faulty->create( 'Alone', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 ) ) );
		self::assertCount( 1, self::column( Schema::CREDENTIALS, 'id' ), 'Nothing more was stored.' );
		self::assertSame( '1', (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT IS_FREE_LOCK(%s)', $this->credentials->name_lock() ) ) );
	}

	public function test_rotation_and_revocation(): void {
		$credential = $this->credentials->create( 'Rotate', CredentialType::BASIC, array(), self::basic( 'u', 'old' ), 1 );

		$this->credentials->rotate_secret( $credential->id, self::basic( 'u', 'new' ) );
		self::assertSame( self::basic( 'u', 'new' ), $this->credentials->secret( $credential ) );
		self::assertSame( 'webhook_craft_credential_secret_invalid', self::failure( fn () => $this->credentials->rotate_secret( $credential->id, array( 'token' => 't' ) ) ), 'The type cannot change.' );

		$revoked = $this->credentials->revoke( $credential->id );
		self::assertFalse( $revoked->is_active() );
		self::assertSame( 'webhook_craft_credential_revoked', self::failure( fn () => $this->credentials->secret( $revoked ) ) );
		self::assertSame( 'webhook_craft_credential_revoked', self::failure( fn () => $this->credentials->rotate_secret( $credential->id, self::basic( 'u', 'x' ) ) ) );
		self::assertSame( 'webhook_craft_credential_not_found', self::failure( fn () => $this->credentials->revoke( $credential->id + 1000 ) ) );
	}

	public function test_a_secret_moved_to_another_credential_cannot_be_read(): void {
		$first  = $this->credentials->create( 'One', CredentialType::BEARER, array(), array( 'token' => 'one' ), 1 );
		$second = $this->credentials->create( 'Two', CredentialType::BEARER, array(), array( 'token' => 'two' ), 1 );
		$table  = self::wpdb()->prefix . Schema::CREDENTIALS;

		$cipher = self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT secret_cipher FROM %i WHERE id = %d', $table, $first->id ) );
		self::wpdb()->update( $table, array( 'secret_cipher' => $cipher ), array( 'id' => $second->id ) );

		$this->expectExceptionMessage( 'webhook_craft_vault_decrypt_failed' );
		$this->credentials->secret( $second );
	}

	public function test_a_failed_revocation_is_an_error_and_never_reports_success(): void {
		$credential = $this->credentials->create( 'Revoke', CredentialType::BEARER, array(), array( 'token' => self::TOKEN ), 1 );
		$faulty     = new CredentialRepository( $this->connection( array( '/SET revoked_at/' ) ), $this->vault, new FixedClock() );

		self::assertSame( 'webhook_craft_database_error', self::failure( fn () => $faulty->revoke( $credential->id ) ) );
		self::assertNull( self::value( Schema::CREDENTIALS, 'revoked_at', $credential->id ), 'The failure is reported, not hidden.' );

		$first  = $this->credentials->revoke( $credential->id );
		$second = $this->credentials->revoke( $credential->id );
		self::assertFalse( $first->is_active() );
		self::assertFalse( $second->is_active(), 'Revoking again succeeds.' );
		self::assertSame( $first->revoked_at, $second->revoked_at, 'The first revocation time is kept.' );
	}

	public function test_a_failed_rotation_is_an_error_not_a_revocation(): void {
		$credential = $this->credentials->create( 'Rotate', CredentialType::BEARER, array(), array( 'token' => 'old' ), 1 );
		$faulty     = new CredentialRepository( $this->connection( array( '/SET secret_cipher/' ) ), $this->vault, new FixedClock() );

		self::assertSame( 'webhook_craft_database_error', self::failure( fn () => $faulty->rotate_secret( $credential->id, array( 'token' => 'new' ) ) ) );
		self::assertSame( array( 'token' => 'old' ), $this->credentials->secret( $credential ) );

		$reader = new CredentialRepository( $this->connection( array( '/^SELECT secret_cipher/' ) ), $this->vault, new FixedClock() );
		self::assertSame( 'webhook_craft_database_error', self::failure( fn () => $reader->secret( $credential ) ), 'A failed read is not "revoked".' );
	}
}
