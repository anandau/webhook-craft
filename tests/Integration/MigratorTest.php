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
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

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
		self::wpdb()->delete( self::wpdb()->options, array( 'option_name' => Migrator::LOCK_OPTION ) );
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
		$migrator = new Migrator( self::wpdb(), new FixedClock() );

		self::assertSame( Migrator::PENDING, $migrator->status() );
		self::assertSame( Migrator::MIGRATED, $migrator->migrate() );
		self::assertSame( Schema::VERSION, $migrator->installed_version() );
		self::assertSame( Migrator::CURRENT, $migrator->status() );

		self::assertSame( array( 'PRIMARY', 'uuid' ), self::unique_indexes( Schema::FLOWS ) );
		self::assertSame( array( 'PRIMARY', 'flow_revision' ), self::unique_indexes( Schema::REVISIONS ) );
		self::assertSame( array( 'PRIMARY', 'uuid' ), self::unique_indexes( Schema::CREDENTIALS ) );

		$engine = self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', self::wpdb()->prefix . Schema::FLOWS ) );
		self::assertSame( 'InnoDB', $engine );
		self::assertNull( self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', self::wpdb()->options, Migrator::LOCK_OPTION ) ), 'The lock is released.' );
	}

	public function test_migrating_again_changes_nothing(): void {
		$first  = new Migrator( self::wpdb(), new FixedClock() );
		$second = new Migrator( self::wpdb(), new FixedClock() );

		self::assertSame( Migrator::CURRENT, $first->migrate() );
		self::assertSame( Migrator::CURRENT, $second->migrate(), 'A later request finds nothing to do.' );
	}

	public function test_a_held_lock_blocks_a_second_migrator_until_it_expires(): void {
		self::uninstall();
		$clock = new FixedClock( '2026-12-16T06:00:00Z' );

		self::wpdb()->insert(
			self::wpdb()->options,
			array(
				'option_name'  => Migrator::LOCK_OPTION,
				'option_value' => (string) ( $clock->now()->getTimestamp() + 60 ),
				'autoload'     => 'no',
			)
		);

		$migrator = new Migrator( self::wpdb(), $clock );
		self::assertSame( Migrator::LOCKED, $migrator->migrate() );
		self::assertSame( 0, $migrator->installed_version(), 'Nothing ran while another migrator held the lock.' );

		$later = new Migrator( self::wpdb(), new FixedClock( '2026-12-16T06:05:00Z' ) );
		self::assertSame( Migrator::MIGRATED, $later->migrate(), 'A stale lock is replaced.' );
		self::assertSame( Schema::VERSION, $later->installed_version() );
	}

	public function test_a_newer_schema_is_left_alone(): void {
		update_option( Migrator::VERSION_OPTION, (string) ( Schema::VERSION + 1 ), true );

		try {
			$migrator = new Migrator( self::wpdb(), new FixedClock() );

			self::assertSame( Migrator::NEWER, $migrator->status() );
			self::assertSame( Migrator::NEWER, $migrator->migrate() );
			self::assertSame( Schema::VERSION + 1, $migrator->installed_version() );
		} finally {
			update_option( Migrator::VERSION_OPTION, (string) Schema::VERSION, true );
		}
	}

	public function test_an_interrupted_install_is_repeated_safely(): void {
		self::uninstall();
		$migrator = new Migrator( self::wpdb(), new FixedClock() );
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
