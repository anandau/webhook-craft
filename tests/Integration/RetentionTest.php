<?php
/**
 * Retention: waiting work that expired, purges of finished replay families, and the settings.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Application\Maintenance\RetentionJob;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRetention;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Rest\HealthController;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * ADR-0027 and D67, on a real database. The clock is fixed at 2026-12-16T06:00:00Z.
 */
final class RetentionTest extends IntegrationTestCase {

	private const NOW = '2026-12-16 06:00:00';

	/**
	 * Vault.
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

		delete_option( DataSettings::RETENTION_OPTION );
		delete_option( DataSettings::UNINSTALL_OPTION );
		delete_option( RetentionJob::HEALTH_OPTION );
		delete_option( RetentionJob::CURSOR_OPTION );

		$this->vault    = self::vault();
		$flows          = new FlowRepository( self::wpdb(), $this->vault, new FixedClock() );
		$flow           = $flows->create( 'Retention', 1 );
		$this->revision = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 0, 1 );
	}

	protected function tearDown(): void {
		delete_option( DataSettings::RETENTION_OPTION );
		delete_option( DataSettings::UNINSTALL_OPTION );
		delete_option( RetentionJob::HEALTH_OPTION );
		delete_option( RetentionJob::CURSOR_OPTION );
		parent::tearDown();
	}

	/**
	 * The outbox.
	 */
	private function outbox(): DeliveryRepository {
		return new DeliveryRepository( self::wpdb(), $this->vault, new FixedClock() );
	}

	/**
	 * The retention store.
	 */
	private static function retention(): DeliveryRetention {
		return new DeliveryRetention( self::wpdb(), new FixedClock() );
	}

	/**
	 * A delivery in a state, created and finished a number of days before now.
	 *
	 * @param string   $status        State.
	 * @param int      $created_days  Days since it was created.
	 * @param int|null $finished_days Days since it finished, null when it has not.
	 */
	private function delivery( string $status, int $created_days, ?int $finished_days ): DeliveryRecord {
		list( $record ) = $this->outbox()->enqueue( new DeliverySource( $this->revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ) ), '{"url":"https://receiver.example/hook"}', null, 'safe_only', 5 );
		$this->age( $record->id, $status, $created_days, $finished_days );

		$read = $this->outbox()->find( $record->id );
		self::assertNotNull( $read );

		return $read;
	}

	/**
	 * A replay of a delivery, in a state.
	 *
	 * @param DeliveryRecord $original      Delivery replayed.
	 * @param int            $sequence      Replay number.
	 * @param string         $status        State.
	 * @param int            $created_days  Days since it was created.
	 * @param int|null       $finished_days Days since it finished.
	 */
	private function replay( DeliveryRecord $original, int $sequence, string $status, int $created_days, ?int $finished_days ): DeliveryRecord {
		list( $replay, $created ) = $this->outbox()->replay( $original, '{"url":"https://receiver.example/hook"}', DeliveryRepository::REPLAY_NEW, $sequence );
		self::assertTrue( $created );
		$this->age( $replay->id, $status, $created_days, $finished_days );

		$read = $this->outbox()->find( $replay->id );
		self::assertNotNull( $read );

		return $read;
	}

	/**
	 * Sets a delivery's state and times.
	 *
	 * @param int      $id            Delivery.
	 * @param string   $status        State.
	 * @param int      $created_days  Days since it was created.
	 * @param int|null $finished_days Days since it finished.
	 */
	private function age( int $id, string $status, int $created_days, ?int $finished_days ): void {
		self::wpdb()->update(
			self::wpdb()->prefix . Schema::DELIVERIES,
			array(
				'status'      => $status,
				'created_at'  => self::days_ago( $created_days ),
				'terminal_at' => null === $finished_days ? null : self::days_ago( $finished_days ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * A UTC time a number of days before now.
	 *
	 * @param int $days Days.
	 */
	private static function days_ago( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', (int) strtotime( self::NOW . ' UTC' ) - $days * DAY_IN_SECONDS );
	}

	/**
	 * Records an attempt of a delivery.
	 *
	 * @param int $delivery_id Delivery.
	 */
	private static function attempt( int $delivery_id ): void {
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::ATTEMPTS,
			array(
				'delivery_id' => $delivery_id,
				'attempt_no'  => 1,
				'started_at'  => self::NOW,
				'outcome'     => 'failed',
			)
		);
	}

	/**
	 * Whether a delivery row is still stored.
	 *
	 * @param int $id Delivery.
	 */
	private static function kept( int $id ): bool {
		return null !== self::value( Schema::DELIVERIES, 'id', $id );
	}

	/**
	 * Rows in a table.
	 *
	 * @param string $table Table constant.
	 */
	private static function rows( string $table ): int {
		return (int) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . $table ) );
	}

	public function test_only_finished_deliveries_past_the_period_are_purged_with_their_attempts(): void {
		$old_failed    = $this->delivery( DeliveryRecord::FAILED, 40, 40 );
		$old_delivered = $this->delivery( DeliveryRecord::DELIVERED, 35, 31 );
		$recent        = $this->delivery( DeliveryRecord::DELIVERED, 40, 29 );
		$queued        = $this->delivery( DeliveryRecord::QUEUED, 40, null );
		$retrying      = $this->delivery( DeliveryRecord::RETRY_WAIT, 40, null );
		$sending       = $this->delivery( DeliveryRecord::SENDING, 40, null );
		$no_end_time   = $this->delivery( DeliveryRecord::FAILED, 40, null );
		self::attempt( $old_failed->id );
		self::attempt( $recent->id );

		self::assertSame( 2, self::retention()->purge( 30, 200 )['purged'] );

		self::assertSame(
			array( false, false, true, true, true, true, true ),
			array_map( static fn ( DeliveryRecord $d ): bool => self::kept( $d->id ), array( $old_failed, $old_delivered, $recent, $queued, $retrying, $sending, $no_end_time ) )
		);
		self::assertSame( array( (string) $recent->id ), self::column( Schema::ATTEMPTS, 'delivery_id' ), 'Attempts go with their delivery only.' );
		self::assertSame( 0, self::retention()->purge( 30, 200 )['purged'], 'Nothing more to purge.' );
	}

	public function test_the_period_is_the_setting(): void {
		$finished = $this->delivery( DeliveryRecord::DELIVERED, 12, 10 );

		DataSettings::save( 14, null );
		( new RetentionJob( self::retention(), new FixedClock() ) )->run();
		self::assertTrue( self::kept( $finished->id ) );

		DataSettings::save( 7, null );
		self::assertSame(
			array(
				'waiting_expired' => 0,
				'purged'          => 1,
			),
			( new RetentionJob( self::retention(), new FixedClock() ) )->run()
		);
		self::assertFalse( self::kept( $finished->id ) );
		self::assertSame(
			array(
				'last_run_at' => '2026-12-16T06:00:00Z',
				'last_purged' => 1,
				'too_large'   => 0,
			),
			RetentionJob::health()
		);
	}

	public function test_a_family_is_kept_while_any_replay_is_recent_and_its_numbering_never_restarts(): void {
		$original = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
		$first    = $this->replay( $original, 1, DeliveryRecord::FAILED, 50, 50 );
		$this->replay( $original, 2, DeliveryRecord::DELIVERED, 5, 5 );
		$nested = $this->replay( $first, 1, DeliveryRecord::FAILED, 45, 45 );

		self::assertSame( 0, self::retention()->purge( 30, 200 )['purged'], 'The second replay is recent: the whole family stays.' );
		self::assertTrue( self::kept( $first->id ) );
		self::assertTrue( self::kept( $nested->id ) );
		// The replay confirmation compares the count an administrator saw with this one
		// (DeliveryActions::replay): a page that saw one replay is still refused after a purge
		// pass, and the next replay is number 3, never a reused number 2.
		self::assertSame( 2, $this->outbox()->replays( $original ) );
		self::assertSame( 1, $this->outbox()->replays( $first ) );
		list( , $created ) = $this->outbox()->replay( $original, '{"url":"https://receiver.example/hook"}', DeliveryRepository::REPLAY_NEW, 2 );
		self::assertFalse( $created, 'Number 2 is still taken.' );
	}

	public function test_a_whole_finished_family_is_purged_together(): void {
		$original = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
		$first    = $this->replay( $original, 1, DeliveryRecord::FAILED, 50, 50 );
		$second   = $this->replay( $original, 2, DeliveryRecord::DELIVERED, 45, 45 );
		$nested   = $this->replay( $first, 1, DeliveryRecord::CANCELLED, 40, 40 );
		self::attempt( $second->id );

		self::assertSame( 4, self::retention()->purge( 30, 200 )['purged'] );
		self::assertSame( 0, self::rows( Schema::DELIVERIES ) );
		self::assertSame( 0, self::rows( Schema::ATTEMPTS ) );
		self::assertFalse( self::kept( $nested->id ) );
	}

	public function test_a_replay_whose_original_is_gone_is_its_own_family(): void {
		$original = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
		$replay   = $this->replay( $original, 1, DeliveryRecord::FAILED, 50, 50 );
		self::wpdb()->delete( self::wpdb()->prefix . Schema::DELIVERIES, array( 'id' => $original->id ) );

		self::assertSame( 1, self::retention()->purge( 30, 200 )['purged'] );
		self::assertFalse( self::kept( $replay->id ) );
	}

	/**
	 * Copies of a finished delivery, as replays of a parent; never decrypted.
	 *
	 * @param DeliveryRecord $seed      Delivery copied.
	 * @param int            $count     Copies.
	 * @param int|null       $parent_id Parent of every copy, or none.
	 * @return list<int> Their IDs.
	 */
	private static function copies( DeliveryRecord $seed, int $count, ?int $parent_id ): array {
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		$ids   = array();
		for ( $copy = 0; $copy < $count; $copy++ ) {
			self::wpdb()->query(
				(string) self::wpdb()->prepare(
					'INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, is_test, dedupe_hash, parent_delivery_id, status, request_cipher, idempotency_key, retry_mode, attempt_count, max_attempts, created_at, updated_at, terminal_at)
					SELECT UUID(), flow_id, revision_id, UUID(), trigger_id, source_type, source_id, is_test, SHA2(UUID(), 256), NULLIF(%d, 0), status, request_cipher, SHA2(UUID(), 256), retry_mode, attempt_count, max_attempts, created_at, updated_at, terminal_at FROM %i WHERE id = %d',
					$table,
					(int) $parent_id,
					$table,
					$seed->id
				)
			);
			$ids[] = (int) self::wpdb()->insert_id;
		}

		return $ids;
	}

	public function test_a_pass_never_deletes_more_than_its_batch_and_continues_where_it_stopped(): void {
		$big   = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
		$small = $this->delivery( DeliveryRecord::FAILED, 59, 59 );
		$last  = $this->delivery( DeliveryRecord::FAILED, 58, 58 );
		self::copies( $big, 149, $big->id );
		self::copies( $small, 99, $small->id );

		$first = self::retention()->purge( 30, 200 );
		self::assertSame( 150, $first['purged'], 'The second family (100) does not fit in the 50 left.' );
		self::assertFalse( $first['wrapped'] );
		self::assertTrue( self::kept( $small->id ) );

		$second = self::retention()->purge( 30, 200, $first['after'] );
		self::assertSame( 101, $second['purged'], 'The next pass starts with the family that waited.' );
		self::assertFalse( self::kept( $last->id ) );
		self::assertSame( 0, self::rows( Schema::DELIVERIES ) );

		$alone = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
		self::copies( $alone, 299, $alone->id );
		self::assertSame( 300, self::retention()->purge( 30, 200 )['purged'], 'A family larger than the batch is purged in a pass of its own.' );
	}

	public function test_kept_families_do_not_hold_back_later_ones(): void {
		$kept = array();
		for ( $family = 0; $family < 3; $family++ ) {
			$original = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
			$this->replay( $original, 1, DeliveryRecord::DELIVERED, 1, 1 );
			$kept[] = $original->id;
		}
		$later = $this->delivery( DeliveryRecord::FAILED, 40, 40 );

		$first = self::retention()->purge( 30, 200, array( '', 0 ) );
		self::assertSame( 1, $first['purged'], 'The kept families are passed over.' );
		self::assertFalse( self::kept( $later->id ) );

		$again = self::retention()->purge( 30, 200, $first['after'] );
		self::assertTrue( $again['wrapped'], 'At the end the cursor starts again.' );
		self::assertSame( DeliveryRetention::START, $again['after'] );

		$job = new RetentionJob( self::retention(), new FixedClock() );
		$job->run();
		$job->run();
		self::assertSame( array( true, true, true ), array_map( static fn ( int $id ): bool => self::kept( $id ), $kept ) );
	}

	public function test_a_family_too_large_is_kept_counted_and_read_within_its_bound(): void {
		$root     = $this->delivery( DeliveryRecord::FAILED, 60, 60 );
		$children = self::copies( $root, 30, $root->id );
		foreach ( $children as $child ) {
			$copy = $this->outbox()->find( $child );
			self::assertNotNull( $copy );
			self::copies( $copy, 20, $child );
		}
		self::assertSame( 631, self::rows( Schema::DELIVERIES ) );

		$connection = $this->connection();
		$result     = ( new DeliveryRetention( $connection, new FixedClock() ) )->purge( 30, 200 );

		self::assertSame( array( 0, 1 ), array( $result['purged'], $result['too_large'] ) );
		self::assertSame( 631, self::rows( Schema::DELIVERIES ), 'Nothing of it is deleted.' );
		self::assertNotSame( array(), $connection->sent );
		foreach ( $connection->sent as $query ) {
			if ( 1 === preg_match( '/WHERE parent_delivery_id IN .* LIMIT (\d+) FOR UPDATE/', $query, $limit ) ) {
				self::assertLessThanOrEqual( DeliveryRetention::MAX_FAMILY + 1, (int) $limit[1], 'No read returns more than the family may have.' );
			}
		}
		self::assertSame( 1, preg_match_all( '/LIMIT 470 FOR UPDATE/', implode( "\n", $connection->sent ) ), 'The grandchildren are read with the 469 places left, plus one.' );

		$job = new RetentionJob( self::retention(), new FixedClock() );
		$job->run();
		$job->run();
		self::assertSame( 1, RetentionJob::health()['too_large'], 'Reported once the cycle ends.' );
	}

	public function test_one_call_is_bounded_on_a_large_outbox(): void {
		$seed  = $this->delivery( DeliveryRecord::DELIVERED, 60, 60 );
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		$total = 10000;
		while ( self::rows( Schema::DELIVERIES ) < $total ) {
			// Copies of the finished seed, each with its own identity.
			self::wpdb()->query(
				(string) self::wpdb()->prepare(
					'INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, is_test, dedupe_hash, status, request_cipher, idempotency_key, retry_mode, attempt_count, max_attempts, created_at, updated_at, terminal_at)
					SELECT UUID(), flow_id, revision_id, UUID(), trigger_id, source_type, source_id, is_test, SHA2(UUID(), 256), status, request_cipher, SHA2(UUID(), 256), retry_mode, attempt_count, max_attempts, created_at, updated_at, terminal_at FROM %i LIMIT %d',
					$table,
					$table,
					$total - self::rows( Schema::DELIVERIES )
				)
			);
		}
		self::assertSame( $total, self::rows( Schema::DELIVERIES ) );
		self::assertTrue( self::kept( $seed->id ) );

		self::assertSame( RetentionJob::BATCH, self::retention()->purge( 30, RetentionJob::BATCH )['purged'] );
		self::assertSame( $total - RetentionJob::BATCH, self::rows( Schema::DELIVERIES ) );

		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET status = %s, terminal_at = NULL', $table, DeliveryRecord::QUEUED ) );
		self::assertSame( RetentionJob::BATCH, self::retention()->expire_waiting( RetentionJob::BATCH ) );
		self::assertSame( (string) RetentionJob::BATCH, self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, DeliveryRecord::CANCELLED ) ) );
	}

	public function test_waiting_work_older_than_seven_days_is_cancelled_without_an_attempt(): void {
		$old_queued   = $this->delivery( DeliveryRecord::QUEUED, 8, null );
		$old_retrying = $this->delivery( DeliveryRecord::RETRY_WAIT, 10, null );
		$young        = $this->delivery( DeliveryRecord::QUEUED, 6, null );
		$sending      = $this->delivery( DeliveryRecord::SENDING, 10, null );

		$result = ( new RetentionJob( self::retention(), new FixedClock() ) )->run();
		self::assertSame( 2, $result['waiting_expired'] );

		foreach ( array( $old_queued, $old_retrying ) as $expired ) {
			$read = $this->outbox()->find( $expired->id );
			self::assertNotNull( $read );
			self::assertSame( array( DeliveryRecord::CANCELLED, DeliveryRetention::WAITING_EXPIRED, self::NOW, 0 ), array( $read->status, $read->last_error_code, self::value( Schema::DELIVERIES, 'terminal_at', $expired->id ), $read->attempt_count ) );
		}
		self::assertSame( DeliveryRecord::QUEUED, $this->outbox()->find( $young->id )?->status );
		self::assertSame( DeliveryRecord::SENDING, $this->outbox()->find( $sending->id )?->status, 'Work being sent is never touched.' );
		self::assertSame( 0, self::rows( Schema::ATTEMPTS ) );

		self::assertSame(
			array(
				'count'   => 2,
				'last_at' => self::NOW,
			),
			self::retention()->expired( 30 ),
			'Health counts them from the outbox.'
		);
	}

	public function test_expired_waiting_deliveries_are_counted_within_the_retention_window(): void {
		// Old cancellations kept by a recent replay, and not purged yet, fall outside the window.
		$kept = $this->delivery( DeliveryRecord::CANCELLED, 50, 40 );
		$this->replay( $kept, 1, DeliveryRecord::DELIVERED, 2, 2 );
		$backlog = $this->delivery( DeliveryRecord::CANCELLED, 45, 35 );
		$edge    = $this->delivery( DeliveryRecord::CANCELLED, 40, 30 );
		$inside  = $this->delivery( DeliveryRecord::CANCELLED, 20, 12 );
		foreach ( array( $kept, $backlog, $edge, $inside ) as $expired ) {
			self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'last_error_code' => DeliveryRetention::WAITING_EXPIRED ), array( 'id' => $expired->id ) );
		}

		self::assertSame(
			array(
				'count'   => 2,
				'last_at' => self::days_ago( 12 ),
			),
			self::retention()->expired( 30 ),
			'Exactly 30 days ago is inside, as for the purge; 35 and 40 days ago are not.'
		);
		self::assertSame(
			array(
				'count'   => 1,
				'last_at' => self::days_ago( 12 ),
			),
			self::retention()->expired( 14 ),
			'A lower setting narrows the window at once, before anything is purged.'
		);
		self::assertSame(
			array(
				'count'   => 0,
				'last_at' => null,
			),
			self::retention()->expired( 7 )
		);
		self::assertSame( 5, self::rows( Schema::DELIVERIES ), 'Nothing was purged: only the count is narrowed.' );

		DataSettings::save( 14, null );
		$data = ( new HealthController( Plugin::rest_services( $this->vault ), new FixedClock() ) )->get()->get_data();
		self::assertIsArray( $data );
		self::assertIsArray( $data['retention'] );
		self::assertSame( array( 14, 1, '2026-12-04T06:00:00Z' ), array( $data['retention']['days'], $data['retention']['waiting_expired'], $data['retention']['last_expired_at'] ), 'Health uses the setting for the window.' );
	}

	public function test_the_settings_are_checked_and_kept(): void {
		self::assertSame(
			array(
				'retention_days'           => 30,
				'delete_data_on_uninstall' => false,
			),
			DataSettings::state()
		);

		foreach ( array( 0, 91, -1 ) as $invalid ) {
			self::assertSame( 'webhook_craft_retention_days_invalid', self::code_of( static fn () => DataSettings::save( $invalid, true ) ) );
		}
		self::assertSame( 30, DataSettings::retention_days(), 'An invalid value changes nothing.' );
		self::assertFalse( DataSettings::deletes_on_uninstall(), 'Nothing is saved with an invalid value.' );

		DataSettings::save( 90, true );
		self::assertSame(
			array(
				'retention_days'           => 90,
				'delete_data_on_uninstall' => true,
			),
			DataSettings::state()
		);

		update_option( DataSettings::RETENTION_OPTION, 'forever' );
		self::assertSame( DataSettings::DEFAULT_RETENTION_DAYS, DataSettings::retention_days(), 'A stored value that is not a period reads as the default.' );
	}
}
