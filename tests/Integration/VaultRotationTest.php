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

		$rotating = self::vault( $new_key, $old_key );
		$rotation = new VaultRotation( self::wpdb(), $rotating );
		self::assertSame(
			array(
				'flow_drafts'          => 1,
				'revision_definitions' => 1,
				'credential_secrets'   => 1,
			),
			$rotation->pending()
		);

		self::assertSame(
			array(
				'resealed' => 3,
				'failed'   => 0,
			),
			$rotation->reseal_batch( 100 )
		);
		self::assertSame( array( 0, 0, 0 ), array_values( (array) $rotation->pending() ) );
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
		self::assertSame(
			array(
				'resealed' => 0,
				'failed'   => 1,
			),
			$rotation->reseal_batch( 10 )
		);
		self::assertSame( $before, self::column( Schema::CREDENTIALS, 'secret_cipher' ) );
		self::assertSame( 1, ( $rotation->pending() ?? array() )['credential_secrets'] );
	}

	public function test_rotation_needs_a_ready_current_key(): void {
		$rotation = new VaultRotation( self::wpdb(), new Vault( new MasterKeyring( null, self::key() ) ) );

		self::assertNull( $rotation->pending() );
		$this->expectExceptionMessage( VaultException::UNAVAILABLE );
		$rotation->reseal_batch( 10 );
	}
}
