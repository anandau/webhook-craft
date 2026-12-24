<?php
/**
 * Bounded queries on a large outbox.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\Watchdog;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryHistory;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Rest\HealthController;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\RecordingScheduler;
use WPVibes\WebhookCraft\Tests\Support\SwitchGate;

/**
 * ARCHITECTURE.md §17.4 with 10,000 finished and 1,000 due deliveries: the screens and the
 * background jobs read a bounded number of rows in a bounded number of queries, and history
 * never reads a request. Query counts and row limits are asserted, never timings. The
 * retention purge's own bound is covered by RetentionTest.
 */
final class BoundedQueriesTest extends IntegrationTestCase {

	private const HISTORY = 10000;

	private const DUE = 1000;

	public function test_screens_and_jobs_stay_bounded_on_a_large_outbox(): void {
		$flow_id = $this->outbox();
		$vault   = self::vault();
		$clock   = new FixedClock();
		$db      = $this->connection();

		// The delivery history: one page, never a request body.
		$db->sent              = array();
		list( $items, $total ) = ( new DeliveryHistory( $db ) )->page( null, null, null, 220, 50 );
		self::assertCount( 50, $items, 'The last page, read by offset.' );
		self::assertSame( self::HISTORY + self::DUE, $total );
		self::assertLessThanOrEqual( 2, count( $db->sent ) );
		self::assert_no_request( $db->sent );

		// The flows list: activity for its flows in a fixed number of grouped queries.
		$db->sent = array();
		$activity = ( new DeliveryHistory( $db ) )->activity( array( $flow_id ), '2000-01-01 00:00:00' );
		self::assertSame( self::HISTORY, $activity[ $flow_id ]['counts'][ DeliveryRecord::DELIVERED ] ?? null );
		self::assertLessThanOrEqual( 2, count( $db->sent ) );
		self::assert_no_request( $db->sent );

		// The watchdog: one batch of due deliveries, never all of them.
		$db->sent  = array();
		$scheduler = new RecordingScheduler();
		$pass      = ( new Watchdog( new DeliveryQueue( $db, $clock ), $scheduler, new DispatchHealth(), new SwitchGate( true ) ) )->run();
		self::assertSame( Watchdog::BATCH, $pass['scheduled'] );
		self::assertCount( Watchdog::BATCH, $scheduler->deliveries );
		self::assertLessThanOrEqual( 2, count( $db->sent ) );
		self::assert_no_request( $db->sent );

		// Health: counts and times in a fixed number of aggregate queries, every one of them on
		// the observed connection: the four queue aggregates (waiting, oldest, overdue and recent
		// problems), one count per encrypted column (five), the retention window's count and the
		// agent calls of the last day (ADR-0029).
		$db->sent = array();
		$health   = ( new HealthController( Plugin::rest_services( $vault, $db ), $clock, $db ) )->report();
		self::assertSame( self::DUE, $health['queue']['waiting'] );
		self::assertSame( 0, $health['retention']['waiting_expired'] );
		$queries = self::queries( $db );
		self::assertCount( 11, $queries );
		self::assertSame( self::DUE, $health['queue']['overdue'], 'The due deliveries are long overdue.' );
		self::assertSame( 0, $health['queue']['problems_last_day'] );
		self::assertCount( 1, array_filter( $queries, static fn ( string $query ): bool => str_contains( $query, 'last_error_code = ' ) ), 'The retention count is observed too.' );
		self::assertCount( 1, array_filter( $queries, static fn ( string $query ): bool => str_contains( $query, Schema::AGENT_AUDIT ) ), 'The agent count is observed too.' );
		self::assertSame(
			array(
				'calls'   => 0,
				'refused' => 0,
			),
			$health['agents']['last_day']
		);
		foreach ( $queries as $query ) {
			self::assertMatchesRegularExpression( '/^SELECT (COUNT|MIN|MAX)\(/i', $query, 'Health only aggregates.' );
		}
	}

	/**
	 * Fills the outbox: 10,000 finished deliveries, then 1,000 due ones, of one flow.
	 */
	private function outbox(): int {
		$vault        = self::vault();
		$flows        = new FlowRepository( self::wpdb(), $vault, new FixedClock() );
		$flow         = $flows->create( 'Large outbox', 1 );
		$revision     = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 0, 1 );
		list( $seed ) = ( new DeliveryRepository( self::wpdb(), $vault, new FixedClock() ) )->enqueue( new DeliverySource( $revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ) ), '{"request":1}', null, 'safe_only', 5 );

		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		self::wpdb()->update(
			$table,
			array(
				'status'      => DeliveryRecord::DELIVERED,
				'terminal_at' => '2026-12-10 06:00:00',
			),
			array( 'id' => $seed->id )
		);
		self::copy( self::HISTORY, null );
		self::copy( self::HISTORY + self::DUE, DeliveryRecord::QUEUED );
		self::assertSame( self::HISTORY + self::DUE, self::rows() );

		return $flow->id;
	}

	/**
	 * Copies finished rows, each with its own identity, until the outbox holds `$total`; with a
	 * status, the copies wait in that status and are due.
	 *
	 * @param int         $total  Rows wanted.
	 * @param string|null $status Status of the copies; null to keep the copied one.
	 */
	private static function copy( int $total, ?string $status ): void {
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		while ( self::rows() < $total ) {
			self::wpdb()->query(
				(string) self::wpdb()->prepare(
					'INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, is_test, dedupe_hash, status, request_cipher, idempotency_key, retry_mode, attempt_count, max_attempts, created_at, updated_at, next_attempt_at, terminal_at)
					SELECT UUID(), flow_id, revision_id, UUID(), trigger_id, source_type, source_id, is_test, SHA2(UUID(), 256), IF(%s = \'\', status, %s), request_cipher, SHA2(UUID(), 256), retry_mode, attempt_count, max_attempts, created_at, updated_at, IF(%s = \'\', next_attempt_at, %s), IF(%s = \'\', terminal_at, NULL) FROM %i WHERE status = %s LIMIT %d',
					$table,
					(string) $status,
					(string) $status,
					(string) $status,
					'2026-12-16 05:00:00',
					(string) $status,
					$table,
					DeliveryRecord::DELIVERED,
					$total - self::rows()
				)
			);
		}
	}

	/**
	 * Rows in the outbox.
	 */
	private static function rows(): int {
		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ) );
	}

	/**
	 * The queries a connection has sent so far.
	 *
	 * @param Connection $db Connection.
	 * @return list<string>
	 */
	private static function queries( Connection $db ): array {
		return $db->sent;
	}

	/**
	 * Asserts that no query reads a frozen request.
	 *
	 * @param array $queries Queries sent.
	 * @phpstan-param list<string> $queries
	 */
	private static function assert_no_request( array $queries ): void {
		foreach ( $queries as $query ) {
			self::assertStringNotContainsString( 'request_cipher', $query, 'History and jobs never read a request.' );
		}
	}
}
