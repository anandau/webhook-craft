<?php
/**
 * Flow repository integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Optimistic locking, encrypted drafts and immutable checksummed revisions (§11).
 */
final class FlowRepositoryTest extends IntegrationTestCase {

	private const SECRET_URL = 'https://example.com/hooks/secret-path-1f9a';

	/**
	 * Repository under test.
	 *
	 * @var FlowRepository
	 */
	private FlowRepository $flows;

	/**
	 * Vault.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	protected function setUp(): void {
		parent::setUp();

		$this->vault = self::vault();
		$this->flows = new FlowRepository( self::wpdb(), $this->vault, new FixedClock() );
	}

	/**
	 * A definition-like JSON carrying the secret URL.
	 *
	 * @param int $n Marker.
	 */
	private static function definition( int $n ): string {
		return '{"n":' . $n . ',"destination":{"url":"' . self::SECRET_URL . '"}}';
	}

	/**
	 * The failure code of a callback.
	 *
	 * @param callable $callback Callback expected to fail.
	 */
	private static function failure( callable $callback ): string {
		try {
			$callback();
		} catch ( PersistenceException | VaultException $e ) {
			return $e->getMessage();
		}

		return 'no failure';
	}

	public function test_create_and_find(): void {
		$flow = $this->flows->create( '  Order to Pabbly  ', 7 );

		self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $flow->uuid );
		self::assertSame( 'Order to Pabbly', $flow->name );
		self::assertFalse( $flow->enabled, 'New flows are never enabled.' );
		self::assertNull( $flow->active_revision_id );
		self::assertFalse( $flow->has_draft );
		self::assertSame( 0, $flow->lock_version );
		self::assertSame( '2026-12-16 06:00:00', $flow->created_at );
		self::assertNull( $this->flows->find( $flow->id + 1000 ) );

		foreach ( array( '', '   ', "bad\nname", str_repeat( 'a', 192 ) ) as $name ) {
			self::assertSame( 'webhook_craft_name_invalid', self::failure( fn () => $this->flows->create( $name, 7 ) ) );
		}
	}

	public function test_drafts_are_encrypted_and_lock_guarded(): void {
		$flow  = $this->flows->create( 'Draft', 1 );
		$saved = $this->flows->save_draft( $flow->id, self::definition( 1 ), 0, 2 );

		self::assertSame( 1, $saved->lock_version );
		self::assertTrue( $saved->has_draft );
		self::assertSame( self::definition( 1 ), $this->flows->draft( $saved ) );

		foreach ( self::column( Schema::FLOWS, 'draft_cipher' ) as $stored ) {
			self::assertStringNotContainsString( 'secret-path', $stored );
			self::assertStringNotContainsString( 'example.com', $stored );
		}

		self::assertSame( 'webhook_craft_flow_conflict', self::failure( fn () => $this->flows->save_draft( $flow->id, self::definition( 2 ), 0, 2 ) ), 'A stale lock writes nothing.' );
		self::assertSame( self::definition( 1 ), $this->flows->draft( $saved ) );
		self::assertSame( 'webhook_craft_flow_not_found', self::failure( fn () => $this->flows->save_draft( $flow->id + 1000, '{}', 0, 2 ) ) );
	}

	public function test_publishing_creates_numbered_immutable_revisions(): void {
		$flow  = $this->flows->create( 'Publish', 1 );
		$first = $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 3 );

		self::assertSame( 1, $first->revision_no );
		self::assertSame( 'wp.post.published', $first->trigger_id );
		self::assertSame( 1, $first->schema_version );
		self::assertSame( $flow->uuid, $first->flow_uuid );

		$after = $this->flows->find( $flow->id );
		self::assertNotNull( $after );
		self::assertSame( $first->id, $after->active_revision_id );
		self::assertSame( 1, $after->lock_version );

		$second = $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 2 ), 1, 3 );
		self::assertSame( 2, $second->revision_no );
		self::assertSame( self::definition( 1 ), $this->flows->definition( $first ), 'Earlier revisions are unchanged.' );
		self::assertSame( self::definition( 2 ), $this->flows->definition( $second ) );

		foreach ( self::column( Schema::REVISIONS, 'definition_cipher' ) as $stored ) {
			self::assertStringNotContainsString( 'example.com', $stored );
		}

		self::assertSame( 'webhook_craft_flow_conflict', self::failure( fn () => $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 3 ), 1, 3 ) ) );
		self::assertSame( array( '1', '2' ), self::column( Schema::REVISIONS, 'revision_no' ), 'A rejected publish leaves no revision behind.' );
	}

	public function test_a_second_publish_with_the_same_lock_creates_no_revision(): void {
		$flow = $this->flows->create( 'Race', 1 );

		$results = array();
		foreach ( array( 1, 2 ) as $n ) {
			$results[] = self::failure( fn () => $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( $n ), 0, 1 ) );
		}

		self::assertSame( array( 'no failure', 'webhook_craft_flow_conflict' ), $results );
		self::assertCount( 1, self::column( Schema::REVISIONS, 'id' ) );
	}

	public function test_a_tampered_or_moved_definition_fails_closed(): void {
		$flow   = $this->flows->create( 'Tamper', 1 );
		$first  = $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 1 );
		$second = $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 2 ), 1, 1 );
		$table  = self::wpdb()->prefix . Schema::REVISIONS;

		// A ciphertext copied from another revision fails its context binding.
		$other = self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT definition_cipher FROM %i WHERE id = %d', $table, $second->id ) );
		self::wpdb()->update( $table, array( 'definition_cipher' => $other ), array( 'id' => $first->id ) );
		self::assertSame( VaultException::DECRYPT_FAILED, self::failure( fn () => $this->flows->definition( $first ) ) );

		// A changed checksum is detected even when the ciphertext is intact.
		self::wpdb()->update( $table, array( 'checksum' => str_repeat( '0', 64 ) ), array( 'id' => $second->id ) );
		self::assertSame( 'webhook_craft_revision_corrupt', self::failure( fn () => $this->flows->definition( $second ) ) );

		// A different key cannot read it at all.
		$stranger = new FlowRepository( self::wpdb(), self::vault(), new FixedClock() );
		self::assertSame( VaultException::KEY_UNKNOWN, self::failure( fn () => $stranger->definition( $first ) ) );
	}

	public function test_enable_disable_and_soft_delete(): void {
		$flow    = $this->flows->create( 'Toggle', 1 );
		$enabled = $this->flows->set_enabled( $flow->id, true, 0, 4 );

		self::assertTrue( $enabled->enabled );
		self::assertSame( 1, $enabled->lock_version );
		self::assertSame( 'webhook_craft_flow_conflict', self::failure( fn () => $this->flows->set_enabled( $flow->id, false, 0, 4 ) ) );

		$revision = $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 1, 4 );
		$this->flows->delete( $flow->id, 2, 4 );

		self::assertNull( $this->flows->find( $flow->id ), 'Deleted flows are hidden.' );
		self::assertSame( array( '0' ), self::column( Schema::FLOWS, 'enabled' ), 'Deleting disables.' );
		self::assertSame( self::definition( 1 ), $this->flows->definition( $revision ), 'Revisions stay for history.' );
		self::assertSame( 'webhook_craft_flow_not_found', self::failure( fn () => $this->flows->set_enabled( $flow->id, true, 3, 4 ) ) );
	}

	public function test_nothing_is_encrypted_without_a_ready_key(): void {
		$flow   = $this->flows->create( 'No key', 1 );
		$locked = new FlowRepository( self::wpdb(), new Vault( new \WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring( null ) ), new FixedClock() );

		self::assertSame( VaultException::UNAVAILABLE, self::failure( fn () => $locked->save_draft( $flow->id, '{}', 0, 1 ) ) );
		self::assertSame( VaultException::UNAVAILABLE, self::failure( fn () => $locked->publish( $flow->id, 'wp.post.published', 1, '{}', 0, 1 ) ) );
		self::assertSame( array(), self::column( Schema::REVISIONS, 'id' ) );

		$after = $this->flows->find( $flow->id );
		self::assertNotNull( $after );
		self::assertSame( 0, $after->lock_version, 'The failed publish rolled back its lock bump.' );
	}

	/**
	 * Lock version and revision count, read on the site's own connection.
	 *
	 * @param int $flow_id Flow ID.
	 * @return array{0: string|null, 1: int}
	 */
	private static function state( int $flow_id ): array {
		return array( self::value( Schema::FLOWS, 'lock_version', $flow_id ), count( self::column( Schema::REVISIONS, 'id' ) ) );
	}

	public function test_a_failed_publish_step_writes_nothing(): void {
		$flow = $this->flows->create( 'Steps', 1 );

		$failures = array(
			'/^START TRANSACTION/'            => 'webhook_craft_database_error',
			'/MAX\(revision_no\)/'            => 'webhook_craft_database_error',
			'/^INSERT INTO .*flow_revisions/' => 'webhook_craft_database_error',
			'/SET active_revision_id/'        => 'webhook_craft_database_error',
			'/^COMMIT/'                       => 'webhook_craft_commit_uncertain',
		);

		foreach ( $failures as $pattern => $code ) {
			$faulty = new FlowRepository( $this->connection( array( $pattern ) ), $this->vault, new FixedClock() );

			self::assertSame( $code, self::code_of( fn () => $faulty->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 1 ) ), $pattern );
			self::assertSame( array( '0', 0 ), self::state( $flow->id ), $pattern . ': nothing was kept.' );
			self::assertNull( self::value( Schema::FLOWS, 'active_revision_id', $flow->id ), $pattern );
		}

		self::assertSame( 1, $this->flows->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 1 )->revision_no );
	}

	public function test_a_failed_write_is_an_error_not_a_conflict(): void {
		$flow   = $this->flows->create( 'Errors', 1 );
		$faulty = new FlowRepository( $this->connection( array( '/^UPDATE /', '/^SELECT id, uuid/' ) ), $this->vault, new FixedClock() );

		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $faulty->find( $flow->id ) ), 'A failed read is not "not found".' );

		$writer = new FlowRepository( $this->connection( array( '/^UPDATE /' ) ), $this->vault, new FixedClock() );
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $writer->set_enabled( $flow->id, true, 0, 1 ) ) );
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $writer->save_draft( $flow->id, '{}', 0, 1 ) ) );
		self::assertSame( array( '0', 0 ), self::state( $flow->id ) );
	}

	public function test_competing_publishes_on_two_connections_create_one_revision(): void {
		$flow   = $this->flows->create( 'Race', 1 );
		$first  = $this->connection();
		$second = $this->connection();
		$second->query( 'SET SESSION innodb_lock_wait_timeout = 1' );

		$one = new FlowRepository( $first, $this->vault, new FixedClock() );
		$two = new FlowRepository( $second, $this->vault, new FixedClock() );

		// The second publish starts while the first holds its transaction open, just before
		// its COMMIT: it waits for the row lock, times out, and rolls back.
		$codes         = array();
		$first->before = array(
			'/^COMMIT/' => function () use ( $two, $flow, &$codes ): void {
				$codes[] = self::code_of( fn () => $two->publish( $flow->id, 'wp.post.published', 1, self::definition( 2 ), 0, 2 ) );
			},
		);

		$revision = $one->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 1 );

		self::assertSame( array( 'webhook_craft_database_error' ), $codes );
		self::assertSame( 1, $revision->revision_no );
		self::assertSame( array( '1', 1 ), self::state( $flow->id ) );

		// Once the first has committed, the same stale lock is a conflict.
		self::assertSame( 'webhook_craft_flow_conflict', self::code_of( fn () => $two->publish( $flow->id, 'wp.post.published', 1, self::definition( 2 ), 0, 2 ) ) );
		self::assertSame( array( '1', 1 ), self::state( $flow->id ) );
	}

	public function test_a_session_replaced_mid_publish_writes_nothing(): void {
		$flow = $this->flows->create( 'Reconnect', 1 );

		$steps = array(
			'/^START TRANSACTION/'            => 'webhook_craft_database_error',
			'/^UPDATE .*SET lock_version/'    => 'webhook_craft_database_error',
			'/^INSERT INTO .*flow_revisions/' => 'webhook_craft_database_error',
			'/SET active_revision_id/'        => 'webhook_craft_database_error',
			'/^COMMIT/'                       => 'webhook_craft_commit_uncertain',
		);

		foreach ( $steps as $pattern => $code ) {
			$connection         = $this->connection();
			$connection->before = array( $pattern => array( $connection, 'reconnect' ) );
			$faulty             = new FlowRepository( $connection, $this->vault, new FixedClock() );

			self::assertSame( $code, self::code_of( fn () => $faulty->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 1 ) ), $pattern );
			self::assertSame( array( '0', 0 ), self::state( $flow->id ), $pattern . ': nothing was autocommitted.' );
			self::assertNull( self::value( Schema::FLOWS, 'active_revision_id', $flow->id ), $pattern );
		}
	}

	public function test_a_committed_publish_is_reported_without_reading_it_back(): void {
		$flow   = $this->flows->create( 'Committed', 1 );
		$faulty = new FlowRepository( $this->connection( array( '/^SELECT r\.id/' ) ), $this->vault, new FixedClock() );

		$revision = $faulty->publish( $flow->id, 'wp.post.published', 1, self::definition( 1 ), 0, 1 );

		self::assertSame( 1, $revision->revision_no );
		self::assertSame( $flow->id, $revision->flow_id );
		self::assertSame( $flow->uuid, $revision->flow_uuid );
		self::assertSame( (string) $revision->id, self::value( Schema::FLOWS, 'active_revision_id', $flow->id ) );
		self::assertSame( self::definition( 1 ), $this->flows->definition( $revision ) );
	}
}
