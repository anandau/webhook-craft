<?php
/**
 * Vault rotation integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Re-encryption with the current key while the previous key still decrypts (decision D13).
 */
final class VaultRotationTest extends IntegrationTestCase {

	public function test_records_move_to_the_new_key_and_survive_removing_the_old_one(): void {
		$old_key = self::key();
		$new_key = self::key();
		$old     = self::vault( $old_key );

		$flows       = new FlowRepository( self::wpdb(), $old, new FixedClock() );
		$credentials = new CredentialRepository( self::wpdb(), $old, new FixedClock() );
		$flow        = $flows->create( 'Rotate', 1 );
		$flows->save_draft( $flow->id, '{"draft":true}', 0, 1 );
		$revision   = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 1, 1 );
		$credential = $credentials->create( 'Token', CredentialType::BEARER, array(), array( 'token' => 'rotate-me' ), 1 );
		$deliveries = new DeliveryRepository( self::wpdb(), $old, new FixedClock() );
		$delivery   = $deliveries->enqueue( new DeliverySource( $revision, wp_generate_uuid4(), 'wp.post.published', 'post', 1, hash( 'sha256', 'rotate' ), 'user:7' ), '{"request":1}', null, 'safe_only', 5 )[0];
		self::assertSame( array( $old->subject_ref( 'user:7' ) ), self::column( Schema::DELIVERIES, 'data_subject_ref' ) );

		$rotating = self::vault( $new_key, $old_key );
		self::assertSame( array( $rotating->subject_ref( 'user:7' ), $old->subject_ref( 'user:7' ) ), $rotating->subject_refs( 'user:7' ), 'Lookups during a rotation try both keys.' );
		$rotation = new VaultRotation( self::wpdb(), $rotating );
		self::assertSame(
			array(
				'flow_drafts'          => 1,
				'revision_definitions' => 1,
				'credential_secrets'   => 1,
				'delivery_requests'    => 1,
				'delivery_subjects'    => 1,
			),
			$rotation->pending()
		);

		$batch = $rotation->reseal_batch( 100 );
		self::assertSame( array( 5, 0, 0, true ), array( $batch['resealed'], $batch['failed'], $batch['skipped'], $batch['complete'] ) );
		self::assertSame( array( 0, 0, 0, 0, 0 ), array_values( (array) $rotation->pending() ) );
		self::assertSame( array( self::vault( $new_key )->subject_ref( 'user:7' ) ), self::column( Schema::DELIVERIES, 'data_subject_ref' ), 'The subject is re-hashed under the new key.' );
		self::assertNotSame( $old->subject_ref( 'user:7' ), self::vault( $new_key )->subject_ref( 'user:7' ) );
		self::assertSame( '{"request":1}', ( new DeliveryRepository( self::wpdb(), self::vault( $new_key ), new FixedClock() ) )->request( $delivery ) );
		self::assertSame( array( (string) $rotating->current_key_id() ), self::column( Schema::CREDENTIALS, 'key_version' ) );

		$after_flows       = new FlowRepository( self::wpdb(), self::vault( $new_key ), new FixedClock() );
		$after_credentials = new CredentialRepository( self::wpdb(), self::vault( $new_key ), new FixedClock() );
		$reloaded          = $after_flows->find( $flow->id );
		self::assertNotNull( $reloaded );
		self::assertSame( '{"draft":true}', $after_flows->draft( $reloaded ) );
		self::assertSame( '{"definition":1}', $after_flows->definition( $revision ), 'The checksum still matches.' );
		self::assertSame( array( 'token' => 'rotate-me' ), $after_credentials->secret( $credential ) );
		self::assertSame( 2, $reloaded->lock_version, 'Rotation does not change lock versions.' );
	}

	public function test_undecryptable_records_are_counted_and_left_alone(): void {
		$stranger    = self::vault();
		$credentials = new CredentialRepository( self::wpdb(), $stranger, new FixedClock() );
		$credentials->create( 'Lost key', CredentialType::BEARER, array(), array( 'token' => 't' ), 1 );
		$before = self::column( Schema::CREDENTIALS, 'secret_cipher' );

		$rotation = new VaultRotation( self::wpdb(), self::vault() );
		$batch    = $rotation->reseal_batch( 10 );
		self::assertSame( array( 0, 1, true ), array( $batch['resealed'], $batch['failed'], $batch['complete'] ) );
		self::assertSame( $before, self::column( Schema::CREDENTIALS, 'secret_cipher' ) );
		self::assertSame( 1, ( $rotation->pending() ?? array() )['credential_secrets'] );
	}

	public function test_rotation_needs_a_ready_current_key(): void {
		$rotation = new VaultRotation( self::wpdb(), new Vault( new MasterKeyring( null, self::key() ) ) );

		self::assertNull( $rotation->pending() );
		$this->expectExceptionMessage( VaultException::UNAVAILABLE );
		$rotation->reseal_batch( 10 );
	}

	public function test_an_unreadable_record_does_not_block_the_records_after_it(): void {
		$old_key = self::key();
		$lost    = new CredentialRepository( self::wpdb(), self::vault(), new FixedClock() );
		$lost->create( 'Lost key', CredentialType::BEARER, array(), array( 'token' => 'lost' ), 1 );
		$kept = ( new CredentialRepository( self::wpdb(), self::vault( $old_key ), new FixedClock() ) )->create( 'Old key', CredentialType::BEARER, array(), array( 'token' => 'kept' ), 1 );

		$rotating = self::vault( self::key(), $old_key );
		$rotation = new VaultRotation( self::wpdb(), $rotating );

		$batches = array();
		$cursor  = array();
		$runs    = 0;
		do {
			$batch     = $rotation->reseal_batch( 1, $cursor );
			$cursor    = $batch['cursor'];
			$batches[] = array( $batch['resealed'], $batch['failed'], $batch['complete'] );
			++$runs;
		} while ( ! $batch['complete'] && $runs < 10 );

		self::assertSame( array( array( 0, 1, false ), array( 1, 0, false ), array( 0, 0, true ) ), $batches );
		self::assertSame( array( 'token' => 'kept' ), ( new CredentialRepository( self::wpdb(), $rotating, new FixedClock() ) )->secret( $kept ) );
		self::assertSame( 1, ( $rotation->pending() ?? array() )['credential_secrets'], 'The unreadable record stays pending, so the previous key is not removed.' );
	}

	public function test_a_credential_ciphertext_and_its_key_id_change_together(): void {
		$old_key = self::key();
		$old     = new CredentialRepository( self::wpdb(), self::vault( $old_key ), new FixedClock() );
		foreach ( array( 'a', 'b', 'c' ) as $token ) {
			$old->create( $token, CredentialType::BEARER, array(), array( 'token' => $token ), 1 );
		}

		$rotation = new VaultRotation( self::wpdb(), self::vault( self::key(), $old_key ) );
		$rotation->reseal_batch( 2 );

		$rows = (array) self::wpdb()->get_results( self::wpdb()->prepare( 'SELECT secret_cipher, key_version FROM %i', self::wpdb()->prefix . Schema::CREDENTIALS ), ARRAY_A );
		self::assertCount( 3, $rows );
		foreach ( $rows as $row ) {
			self::assertIsArray( $row );
			$prefix = Vault::key_prefix( (string) $row['key_version'] );
			self::assertSame( $prefix, substr( (string) $row['secret_cipher'], 0, strlen( $prefix ) ), 'The key ID names the key of the ciphertext.' );
		}
	}

	public function test_a_secret_changed_during_rotation_is_not_overwritten(): void {
		$old_key    = self::key();
		$new_key    = self::key();
		$credential = ( new CredentialRepository( self::wpdb(), self::vault( $old_key ), new FixedClock() ) )->create( 'Busy', CredentialType::BEARER, array(), array( 'token' => 'before' ), 1 );
		$current    = new CredentialRepository( self::wpdb(), self::vault( $new_key, $old_key ), new FixedClock() );

		$connection         = $this->connection();
		$connection->before = array(
			'/^UPDATE .*SET secret_cipher = .*key_version/' => function () use ( $current, $credential ): void {
				$current->rotate_secret( $credential->id, array( 'token' => 'after' ) );
			},
		);

		$batch = ( new VaultRotation( $connection, self::vault( $new_key, $old_key ) ) )->reseal_batch( 10 );

		self::assertSame( array( 0, 1 ), array( $batch['resealed'], $batch['skipped'] ) );
		self::assertSame( array( 'token' => 'after' ), $current->secret( $credential ), 'The concurrent change wins.' );
	}

	public function test_failed_queries_are_errors_not_zero_counts(): void {
		( new CredentialRepository( self::wpdb(), self::vault(), new FixedClock() ) )->create( 'One', CredentialType::BEARER, array(), array( 'token' => 't' ), 1 );

		$counting = new VaultRotation( $this->connection( array( '/^SELECT COUNT/' ) ), self::vault() );
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $counting->pending() ) );

		$scanning = new VaultRotation( $this->connection( array( '/^SELECT id FROM/' ) ), self::vault() );
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $scanning->reseal_batch( 10 ) ) );

		$reading = new VaultRotation( $this->connection( array( '/^SELECT uuid, secret_cipher/' ) ), self::vault() );
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $reading->reseal_batch( 10 ) ) );
	}
}
