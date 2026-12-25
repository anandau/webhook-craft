<?php
/**
 * Migrator integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;

/**
 * Fresh install, idempotence, locking and fail-closed versions (ARCHITECTURE.md §15).
 */
final class MigratorTest extends IntegrationTestCase {

	/**
	 * Drops the plugin's tables and version, as on a site that never had the plugin.
	 */
	private static function uninstall(): void {
		foreach ( Schema::tables_by_version() as $tables ) {
			foreach ( $tables as $table ) {
				self::wpdb()->query( (string) self::wpdb()->prepare( 'DROP TABLE IF EXISTS %i', self::wpdb()->prefix . $table ) );
			}
		}

		delete_option( Migrator::VERSION_OPTION );
	}

	/**
	 * Whether one of the plugin's tables exists.
	 *
	 * @param string $table Table constant.
	 */
	private static function table_exists( string $table ): bool {
		return '1' === (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', self::wpdb()->prefix . $table ) );
	}

	/**
	 * The migrator's session lock name for this site.
	 */
	private static function lock_name(): string {
		return (string) self::wpdb()->get_var( self::wpdb()->prepare( "SELECT CONCAT('webhook_craft_migrate_', LEFT(SHA2(CONCAT(DATABASE(), '.', %s), 256), 32))", self::wpdb()->prefix ) );
	}

	/**
	 * Runs a callback with database errors kept out of the test output.
	 *
	 * @param callable(): void $callback Callback.
	 */
	private static function quietly( callable $callback ): void {
		$suppressed = self::wpdb()->suppress_errors( true );

		try {
			$callback();
		} finally {
			self::wpdb()->suppress_errors( $suppressed );
		}
	}

	/**
	 * Creates one table of the current schema with a changed definition, before migrating.
	 *
	 * @param string $table   Table constant.
	 * @param string $search  Text of the normal definition.
	 * @param string $replace Replacement.
	 */
	private static function create_altered( string $table, string $search, string $replace ): void {
		foreach ( Schema::migration( 1, self::wpdb()->prefix, self::wpdb()->get_charset_collate() ) as $statement ) {
			if ( str_contains( $statement, self::wpdb()->prefix . $table . ' (' ) ) {
				self::assertStringContainsString( $search, $statement );
				self::wpdb()->query( str_replace( $search, $replace, $statement ) );
			}
		}
	}

	/**
	 * Names of a table's unique indexes.
	 *
	 * @param string $table Table constant.
	 * @return list<string>
	 */
	private static function unique_indexes( string $table ): array {
		$names = array();
		foreach ( (array) self::wpdb()->get_results( self::wpdb()->prepare( 'SHOW INDEX FROM %i', self::wpdb()->prefix . $table ), ARRAY_A ) as $row ) {
			if ( is_array( $row ) && '0' === (string) $row['Non_unique'] ) {
				$names[] = (string) $row['Key_name'];
			}
		}

		return array_values( array_unique( $names ) );
	}

	public function test_a_fresh_install_creates_the_tables_and_records_the_version(): void {
		self::uninstall();
		$migrator = new Migrator( self::wpdb() );

		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertSame( Migrator::CURRENT, $migrator->status() );
		self::assertSame( '1', (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT IS_FREE_LOCK(%s)', self::lock_name() ) ), 'The lock is released.' );

		$collation = self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', self::wpdb()->prefix . Schema::CREDENTIALS, 'secret_cipher' ) );
		self::assertSame( 'ascii_bin', $collation, 'Ciphertexts compare byte for byte.' );

		self::assertSame( array( 'PRIMARY', 'uuid' ), self::unique_indexes( Schema::FLOWS ) );
		self::assertSame( array( 'PRIMARY', 'flow_revision' ), self::unique_indexes( Schema::REVISIONS ) );
		self::assertSame( array( 'PRIMARY', 'uuid' ), self::unique_indexes( Schema::CREDENTIALS ) );

		$engine = self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', self::wpdb()->prefix . Schema::FLOWS ) );
		self::assertSame( 'InnoDB', $engine );
	}

	public function test_migrating_again_changes_nothing(): void {
		$first  = new Migrator( self::wpdb() );
		$second = new Migrator( self::wpdb() );

		self::assertSame( Migrator::CURRENT, $first->migrate() );
		self::assertSame( Migrator::CURRENT, $second->migrate(), 'A later request finds nothing to do.' );
	}

	public function test_a_lock_held_by_another_connection_blocks_migrating_and_is_never_taken_over(): void {
		self::uninstall();
		$other = $this->connection();
		self::assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) ) );

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::LOCKED, $migrator->migrate() );
		self::assertSame( 0, $migrator->installed_version(), 'Nothing ran while another migrator held the lock.' );
		self::assertSame( (string) $other->id(), (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT IS_USED_LOCK(%s)', self::lock_name() ) ), 'The owner still holds its lock: a blocked migrator releases nothing.' );

		$other->query( (string) $other->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
	}

	public function test_a_migrator_that_waited_rereads_the_version_under_the_lock(): void {
		self::uninstall();
		$late = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $late->status() );

		// Another request migrates; this request's option cache still says "pending".
		$other = $this->connection();
		self::assertSame( Migrator::MIGRATED, ( new Migrator( self::wpdb() ) )->migrate() );
		wp_cache_set( 'alloptions', array_merge( (array) wp_cache_get( 'alloptions', 'options' ), array( Migrator::VERSION_OPTION => '0' ) ), 'options' );
		self::assertSame( Migrator::PENDING, $late->status() );

		self::assertSame( Migrator::CURRENT, $late->migrate(), 'The stored version is read again under the lock.' );
		self::assertSame( Migrator::CURRENT, $late->status(), 'The stale cache entry is dropped.' );
		self::assertSame( (string) Schema::VERSION, (string) $other->get_var( $other->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $other->options, Migrator::VERSION_OPTION ) ) );
	}

	public function test_a_table_that_is_not_innodb_is_not_accepted(): void {
		self::uninstall();

		try {
			self::create_altered( Schema::FLOWS, 'ENGINE=InnoDB', 'ENGINE=MyISAM' );

			$migrator = new Migrator( self::wpdb() );
			self::assertSame( Migrator::FAILED, $migrator->migrate() );
			self::assertSame( 0, $migrator->installed_version(), 'The version is not raised.' );
		} finally {
			self::uninstall();
		}
	}

	public function test_a_missing_unique_index_is_not_accepted(): void {
		self::uninstall();

		try {
			self::create_altered( Schema::REVISIONS, "  UNIQUE KEY flow_revision (flow_id,revision_no),\n", '' );

			// Duplicate revision numbers make adding the unique index fail.
			foreach ( array( 1, 2 ) as $id ) {
				self::wpdb()->insert(
					self::wpdb()->prefix . Schema::REVISIONS,
					array(
						'id'                => $id,
						'flow_id'           => 1,
						'revision_no'       => 1,
						'trigger_id'        => 'wp.post.published',
						'schema_version'    => 1,
						'definition_cipher' => 'x',
						'checksum'          => str_repeat( '0', 64 ),
						'created_at'        => '2026-12-16 06:00:00',
					)
				);
			}

			$migrator = new Migrator( self::wpdb() );
			self::quietly( fn () => self::assertSame( Migrator::FAILED, $migrator->migrate() ) );
			self::assertSame( 0, $migrator->installed_version(), 'The version is not raised.' );
		} finally {
			self::uninstall();
		}
	}

	public function test_a_failed_version_write_is_a_failure_and_the_step_is_retried(): void {
		self::uninstall();
		$migrator = new Migrator( $this->connection( array( '/INSERT IGNORE INTO .*webhook_craft_db_version/' ) ) );

		self::assertSame( Migrator::FAILED, $migrator->migrate() );
		self::assertNull( self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', self::wpdb()->options, Migrator::VERSION_OPTION ) ) );
		self::assertSame( Migrator::MIGRATED, ( new Migrator( self::wpdb() ) )->migrate(), 'The step is retried.' );
	}

	public function test_a_migrator_that_loses_its_lock_mid_step_cannot_advance_the_version(): void {
		self::uninstall();
		$owner     = $this->connection();
		$successor = $this->connection();

		// While the owner verifies the step, its session lock ends (as when wpdb reconnects)
		// and another migrator takes the lock.
		$owner->before = array(
			'/information_schema\.TABLES/' => function () use ( $owner, $successor ): void {
				$owner->query( (string) $owner->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
				$successor->query( (string) $successor->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
			},
		);

		self::assertSame( Migrator::FAILED, ( new Migrator( $owner ) )->migrate() );
		self::assertNull( self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', self::wpdb()->options, Migrator::VERSION_OPTION ) ), 'The version was not advanced.' );
		self::assertSame( (string) $successor->id(), (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT IS_USED_LOCK(%s)', self::lock_name() ) ), 'The successor keeps its lock.' );

		$successor->query( (string) $successor->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}

	public function test_a_version_1_site_is_upgraded_to_the_delivery_table(): void {
		self::wpdb()->query( (string) self::wpdb()->prepare( 'DROP TABLE IF EXISTS %i', self::wpdb()->prefix . Schema::DELIVERIES ) );
		update_option( Migrator::VERSION_OPTION, '1', true );

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertTrue( self::table_exists( Schema::DELIVERIES ) );
		$unique = self::unique_indexes( Schema::DELIVERIES );
		sort( $unique );
		self::assertSame( array( 'PRIMARY', 'dedupe_hash', 'uuid' ), $unique );
	}

	public function test_a_version_2_site_is_upgraded_to_the_attempt_table_keeping_its_deliveries(): void {
		$deliveries = self::wpdb()->prefix . Schema::DELIVERIES;
		self::wpdb()->query( (string) self::wpdb()->prepare( "INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, is_test, dedupe_hash, status, idempotency_key, retry_mode, attempt_count, max_attempts, created_at, updated_at) VALUES ('0b4c3a10-1111-4222-8333-944455556666', 1, 1, '0b4c3a10-1111-4222-8333-944455556667', 'wp.post.published', 0, %s, 'queued', 'k', 'safe_only', 0, 5, '2026-12-16 06:00:00', '2026-12-16 06:00:00')", $deliveries, str_repeat( 'a', 64 ) ) );
		self::wpdb()->query( (string) self::wpdb()->prepare( 'DROP TABLE IF EXISTS %i', self::wpdb()->prefix . Schema::ATTEMPTS ) );
		update_option( Migrator::VERSION_OPTION, '2', true );

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertTrue( self::table_exists( Schema::ATTEMPTS ) );
		$unique = self::unique_indexes( Schema::ATTEMPTS );
		sort( $unique );
		self::assertSame( array( 'PRIMARY', 'delivery_attempt' ), $unique );
		self::assertSame( '1', (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', $deliveries ) ), 'Deliveries are kept.' );
	}

	public function test_a_version_5_site_gains_the_agent_tables_keeping_its_data(): void {
		foreach ( array( Schema::AGENT_AUDIT, Schema::AGENT_QUOTA ) as $table ) {
			self::wpdb()->query( (string) self::wpdb()->prepare( 'DROP TABLE IF EXISTS %i', self::wpdb()->prefix . $table ) );
		}
		update_option( Migrator::VERSION_OPTION, '5', true );
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::REVEALS,
			array(
				'delivery_id' => 7,
				'user_id'     => 1,
				'revealed_at' => '2026-12-01 00:00:00',
			)
		);

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertTrue( self::table_exists( Schema::AGENT_AUDIT ) );
		self::assertTrue( self::table_exists( Schema::AGENT_QUOTA ) );
		$unique = self::unique_indexes( Schema::AGENT_QUOTA );
		self::assertSame( array( 'PRIMARY' ), $unique, 'One row per user and minute.' );
		self::assertSame( '1', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::REVEALS ) ), 'Existing data is kept.' );
	}

	public function test_a_version_6_site_gains_the_ai_request_table_keeping_its_data(): void {
		self::wpdb()->query( (string) self::wpdb()->prepare( 'DROP TABLE IF EXISTS %i', self::wpdb()->prefix . Schema::AI_REQUESTS ) );
		update_option( Migrator::VERSION_OPTION, '6', true );
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::AGENT_AUDIT,
			array(
				'user_id'    => 1,
				'ability'    => 'webhook-craft/list-flows',
				'outcome'    => 'ok',
				'created_at' => '2026-12-01 00:00:00',
			)
		);

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( 7, $migrator->installed_version() );
		self::assertTrue( self::table_exists( Schema::AI_REQUESTS ) );
		self::assertSame( array( 'PRIMARY' ), self::unique_indexes( Schema::AI_REQUESTS ) );
		self::assertSame( '1', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::AGENT_AUDIT ) ), 'Existing data is kept.' );
	}

	public function test_a_version_4_site_gains_the_subject_column_and_the_reveal_table_keeping_its_deliveries(): void {
		self::wpdb()->query( (string) self::wpdb()->prepare( 'ALTER TABLE %i DROP COLUMN data_subject_cipher', self::wpdb()->prefix . Schema::DELIVERIES ) );
		self::wpdb()->query( (string) self::wpdb()->prepare( 'DROP TABLE IF EXISTS %i', self::wpdb()->prefix . Schema::REVEALS ) );
		update_option( Migrator::VERSION_OPTION, '4', true );
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::DELIVERIES,
			array(
				'uuid'            => wp_generate_uuid4(),
				'event_uuid'      => wp_generate_uuid4(),
				'trigger_id'      => 'wp.post.published',
				'dedupe_hash'     => str_repeat( 'b', 64 ),
				'status'          => 'delivered',
				'idempotency_key' => str_repeat( 'c', 64 ),
				'retry_mode'      => 'safe_only',
				'created_at'      => '2026-12-01 00:00:00',
				'updated_at'      => '2026-12-01 00:00:00',
			)
		);

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertSame( '1', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ) ), 'The delivery was kept.' );
		self::assertSame( 'ascii_bin', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', self::wpdb()->prefix . Schema::DELIVERIES, 'data_subject_cipher' ) ) );
		self::assertTrue( self::table_exists( Schema::REVEALS ) );
	}

	public function test_a_version_3_site_gains_the_parent_index_keeping_its_deliveries(): void {
		self::wpdb()->query( (string) self::wpdb()->prepare( 'ALTER TABLE %i DROP INDEX parent', self::wpdb()->prefix . Schema::DELIVERIES ) );
		update_option( Migrator::VERSION_OPTION, '3', true );
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::DELIVERIES,
			array(
				'uuid'            => wp_generate_uuid4(),
				'event_uuid'      => wp_generate_uuid4(),
				'trigger_id'      => 'wp.post.published',
				'dedupe_hash'     => str_repeat( 'b', 64 ),
				'status'          => 'delivered',
				'idempotency_key' => str_repeat( 'c', 64 ),
				'retry_mode'      => 'safe_only',
				'created_at'      => '2026-12-01 00:00:00',
				'updated_at'      => '2026-12-01 00:00:00',
			)
		);

		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertSame( '1', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ) ), 'The delivery was kept.' );
		self::assertSame( 'parent_delivery_id', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s', self::wpdb()->prefix . Schema::DELIVERIES, 'parent' ) ) );
	}

	public function test_a_session_lost_while_applying_the_schema_makes_no_further_change(): void {
		$revisions = preg_quote( Schema::REVISIONS, '/' );

		// Where the migrator's session ends, and which tables exist by then.
		$cases = array(
			'killed before the second table is prepared' => array( '/^PREPARE .*' . $revisions . '/', 'kill', array( Schema::FLOWS ) ),
			'replaced before the first change runs'      => array( '/^EXECUTE /', 'reconnect', array() ),
		);

		foreach ( $cases as $label => list( $pattern, $how, $created ) ) {
			self::uninstall();
			$owner     = $this->connection();
			$successor = $this->connection();
			$id        = $owner->id();

			$owner->before = array(
				$pattern => function () use ( $owner, $successor, $how, $id ): void {
					if ( 'kill' === $how ) {
						$successor->query( 'KILL CONNECTION ' . $id );
					} else {
						$owner->reconnect();
					}

					// Taken as soon as the server has ended the owner's session.
					$successor->query( (string) $successor->prepare( 'SELECT GET_LOCK(%s, 10)', self::lock_name() ) );
				},
			);

			self::quietly( fn () => self::assertSame( Migrator::FAILED, ( new Migrator( $owner ) )->migrate(), $label ) );

			foreach ( array( Schema::FLOWS, Schema::REVISIONS, Schema::CREDENTIALS ) as $table ) {
				self::assertSame( in_array( $table, $created, true ), self::table_exists( $table ), $label . ': ' . $table );
			}
			self::assertNull( self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', self::wpdb()->options, Migrator::VERSION_OPTION ) ), $label . ': the version was not advanced.' );
			self::assertSame( (string) $successor->id(), (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT IS_USED_LOCK(%s)', self::lock_name() ) ), $label . ': the successor keeps its lock.' );

			$successor->query( (string) $successor->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( Migrator::VERSION_OPTION, 'options' );
			self::assertSame( Migrator::MIGRATED, ( new Migrator( self::wpdb() ) )->migrate(), $label . ': a later run completes the step.' );
		}
	}

	public function test_an_id_without_auto_increment_is_repaired_or_not_accepted(): void {
		self::uninstall();

		try {
			self::create_altered( Schema::CREDENTIALS, 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,', 'id bigint(20) unsigned NOT NULL,' );

			$migrator = new Migrator( self::wpdb() );
			$result   = '';
			self::quietly(
				function () use ( $migrator, &$result ): void {
					$result = $migrator->migrate();
				}
			);

			// Either dbDelta repaired the column and the step passed, or it failed closed.
			$extra = (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', self::wpdb()->prefix . Schema::CREDENTIALS, 'id' ) );
			if ( Migrator::MIGRATED === $result ) {
				self::assertStringContainsString( 'auto_increment', strtolower( $extra ), 'A version is recorded only for a usable table.' );
			} else {
				self::assertSame( Migrator::FAILED, $result );
				self::assertSame( 0, $migrator->installed_version() );
			}
		} finally {
			self::uninstall();
		}
	}

	public function test_a_prefix_only_unique_index_is_not_accepted(): void {
		self::uninstall();

		try {
			self::create_altered( Schema::FLOWS, 'UNIQUE KEY uuid (uuid)', 'UNIQUE KEY uuid (uuid(1))' );

			$migrator = new Migrator( self::wpdb() );
			self::quietly( fn () => self::assertSame( Migrator::FAILED, $migrator->migrate() ) );
			self::assertSame( 0, $migrator->installed_version() );
		} finally {
			self::uninstall();
		}
	}

	public function test_an_unreadable_version_is_unknown_and_left_alone(): void {
		update_option( Migrator::VERSION_OPTION, 'one', true );

		try {
			$migrator = new Migrator( self::wpdb() );
			self::assertSame( Migrator::UNKNOWN, $migrator->status() );
			self::assertSame( Migrator::UNKNOWN, $migrator->migrate() );
			self::assertSame( 'one', get_option( Migrator::VERSION_OPTION ) );
		} finally {
			update_option( Migrator::VERSION_OPTION, (string) Schema::VERSION, true );
		}
	}

	public function test_a_failed_lock_query_is_a_failure(): void {
		self::uninstall();
		$migrator = new Migrator( $this->connection( array( '/GET_LOCK/' ) ) );

		self::assertSame( Migrator::FAILED, $migrator->migrate() );
		self::assertSame( 0, $migrator->installed_version() );
	}

	public function test_a_newer_schema_is_left_alone(): void {
		update_option( Migrator::VERSION_OPTION, (string) ( Schema::VERSION + 1 ), true );

		try {
			$migrator = new Migrator( self::wpdb() );

			self::assertSame( Migrator::NEWER, $migrator->status() );
			self::assertSame( Migrator::NEWER, $migrator->migrate() );
			self::assertSame( Schema::VERSION + 1, $migrator->installed_version() );
		} finally {
			update_option( Migrator::VERSION_OPTION, (string) Schema::VERSION, true );
		}
	}

	public function test_an_interrupted_install_is_repeated_safely(): void {
		self::uninstall();
		$migrator = new Migrator( self::wpdb() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );

		// The tables exist but the version was never recorded, as after a crash mid-step.
		delete_option( Migrator::VERSION_OPTION );
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::CREDENTIALS,
			array(
				'uuid'               => wp_generate_uuid4(),
				'name'               => 'kept',
				'type'               => 'bearer',
				'public_config_json' => '{}',
				'secret_cipher'      => 'x',
				'key_version'        => 'x',
				'created_at'         => '2026-12-16 06:00:00',
				'updated_at'         => '2026-12-16 06:00:00',
			)
		);

		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( array( 'kept' ), self::column( Schema::CREDENTIALS, 'name' ), 'Re-running a step keeps existing rows.' );
	}
}
