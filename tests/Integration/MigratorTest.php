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

	public function test_a_version_that_was_not_stored_is_a_failure(): void {
		self::uninstall();
		$keep = static fn ( mixed $value, mixed $old ): mixed => $old;
		add_filter( 'pre_update_option_' . Migrator::VERSION_OPTION, $keep, 10, 2 );

		try {
			$migrator = new Migrator( self::wpdb() );
			self::assertSame( Migrator::FAILED, $migrator->migrate() );
			self::assertSame( 0, $migrator->installed_version() );
		} finally {
			remove_filter( 'pre_update_option_' . Migrator::VERSION_OPTION, $keep, 10 );
		}

		self::assertSame( Migrator::MIGRATED, ( new Migrator( self::wpdb() ) )->migrate(), 'The step is retried.' );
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
