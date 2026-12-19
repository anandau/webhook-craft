<?php
/**
 * Integration tests for the delivery outbox.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * The outbox: one row per flow and event identity, encrypted requests, checked queries.
 */
final class DeliveryRepositoryTest extends IntegrationTestCase {

	private const REQUEST = '{"v":1,"url":"https://example.com/hook/secret-path"}';

	/**
	 * Vault over synthetic keys.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	/**
	 * The published revision deliveries belong to.
	 *
	 * @var RevisionRecord
	 */
	private RevisionRecord $revision;

	protected function setUp(): void {
		parent::setUp();

		$this->vault    = self::vault();
		$flows          = new FlowRepository( self::wpdb(), $this->vault, new FixedClock() );
		$flow           = $flows->create( 'Outbox', 1 );
		$this->revision = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 0, 1 );
	}

	/**
	 * A source for an event.
	 *
	 * @param string $identity Event identity.
	 */
	private function source( string $identity ): DeliverySource {
		return new DeliverySource( $this->revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', $identity ) );
	}

	/**
	 * A repository on a connection.
	 *
	 * @param \wpdb|null $wpdb Connection.
	 */
	private function repository( ?\wpdb $wpdb = null ): DeliveryRepository {
		return new DeliveryRepository( $wpdb ?? self::wpdb(), $this->vault, new FixedClock() );
	}

	public function test_a_queued_delivery_stores_its_request_encrypted(): void {
		list( $delivery, $created ) = $this->repository()->enqueue( $this->source( 'a' ), self::REQUEST, null, 'safe_only', 5 );

		self::assertTrue( $created );
		self::assertSame( DeliveryRecord::QUEUED, $delivery->status );
		self::assertTrue( $delivery->has_request );
		self::assertSame( $this->revision->flow_id, $delivery->flow_id );
		self::assertSame( $this->revision->id, $delivery->revision_id );
		self::assertSame( array( 'post', 7 ), array( $delivery->source_type, $delivery->source_id ) );
		self::assertSame( array( 0, 5, 'safe_only' ), array( $delivery->attempt_count, $delivery->max_attempts, $delivery->retry_mode ) );
		self::assertSame( 1, preg_match( '/^[0-9a-f]{64}$/', $delivery->idempotency_key ) );
		self::assertNotNull( $delivery->next_attempt_at );
		self::assertNull( $delivery->terminal_at );
		self::assertSame( self::REQUEST, $this->repository()->request( $delivery ) );

		foreach ( self::column( Schema::DELIVERIES, 'request_cipher' ) as $stored ) {
			self::assertStringNotContainsString( 'example.com', (string) $stored, 'No plaintext URL at rest.' );
		}

		$moved = new DeliveryRecord( $delivery->id, wp_generate_uuid4(), $delivery->flow_id, $delivery->revision_id, $delivery->event_uuid, $delivery->trigger_id, null, null, $delivery->dedupe_hash, $delivery->status, true, null, $delivery->idempotency_key, 'safe_only', 0, 5, null, null, $delivery->created_at, null );
		self::assertNotSame( '', self::code_of( fn () => $this->repository()->request( $moved ) ), 'The request is bound to its delivery.' );
	}

	public function test_the_same_identity_is_written_once(): void {
		$first  = $this->repository()->enqueue( $this->source( 'same' ), self::REQUEST, null, 'safe_only', 5 );
		$second = $this->repository()->enqueue( $this->source( 'same' ), '{"other":true}', null, 'safe_only', 5 );
		$failed = $this->repository()->record_preparation_failure( $this->source( 'same' ), 'webhook_craft_invalid_url', 'safe_only', 0 );

		self::assertTrue( $first[1] );
		self::assertFalse( $second[1] );
		self::assertFalse( $failed[1] );
		self::assertSame( $first[0]->id, $second[0]->id );
		self::assertSame( $first[0]->id, $failed[0]->id );
		self::assertSame( self::REQUEST, $this->repository()->request( $second[0] ), 'The first write wins.' );
		self::assertCount( 1, self::column( Schema::DELIVERIES, 'id' ) );
	}

	public function test_concurrent_writers_of_one_identity_leave_one_row(): void {
		$other  = $this->connection();
		$writer = $this->repository( $other );
		$source = $this->source( 'race' );

		// The other connection writes the same identity just before this one inserts.
		$mine         = $this->connection();
		$mine->before = array(
			'/^INSERT INTO .*webhook_craft_deliveries/' => function () use ( $writer, $source ): void {
				$writer->enqueue( $source, '{"from":"other"}', null, 'safe_only', 5 );
			},
		);

		list( $delivery, $created ) = $this->repository( $mine )->enqueue( $source, self::REQUEST, null, 'safe_only', 5 );

		self::assertFalse( $created );
		self::assertSame( '{"from":"other"}', $this->repository()->request( $delivery ) );
		self::assertCount( 1, self::column( Schema::DELIVERIES, 'id' ) );
	}

	public function test_a_preparation_failure_is_terminal_and_holds_no_request(): void {
		list( $delivery, $created ) = $this->repository()->record_preparation_failure( $this->source( 'bad' ), 'webhook_craft_text_body_not_string', 'safe_only', 0 );

		self::assertTrue( $created );
		self::assertSame( DeliveryRecord::PREPARATION_FAILED, $delivery->status );
		self::assertFalse( $delivery->has_request );
		self::assertSame( 'webhook_craft_text_body_not_string', $delivery->last_error_code );
		self::assertNull( $delivery->next_attempt_at );
		self::assertNotNull( $delivery->terminal_at );
		self::assertSame( 'webhook_craft_request_not_found', self::code_of( fn () => $this->repository()->request( $delivery ) ) );
	}

	public function test_failed_queries_are_errors(): void {
		$insert = $this->repository( $this->connection( array( '/^INSERT INTO .*webhook_craft_deliveries/' ) ) );
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $insert->enqueue( $this->source( 'x' ), self::REQUEST, null, 'safe_only', 5 ) ) );

		// A fresh insert reads nothing back: its record is the row written (ADR-0021 §8).
		$read                      = $this->repository( $this->connection( array( '/^SELECT .*WHERE dedupe_hash/' ) ) );
		list( $written, $created ) = $read->enqueue( $this->source( 'y' ), self::REQUEST, null, 'safe_only', 5 );
		self::assertTrue( $created );
		self::assertEquals( $this->repository()->find( $written->id ), $written );

		// A duplicate reads the existing row, and a failed read is an error.
		self::assertSame( 'webhook_craft_database_error', self::code_of( fn () => $read->enqueue( $this->source( 'y' ), self::REQUEST, null, 'safe_only', 5 ) ) );

		self::assertSame( 'webhook_craft_invalid_dedupe_hash', self::code_of( fn () => $this->repository()->enqueue( new DeliverySource( $this->revision, wp_generate_uuid4(), 'wp.post.published', null, null, 'not-a-hash' ), self::REQUEST, null, 'safe_only', 5 ) ) );
	}
}
