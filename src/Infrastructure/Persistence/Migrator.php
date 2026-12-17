<?php
/**
 * Schema migrator.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Applies the ordered schema migrations (ARCHITECTURE.md §15; ADR-0015).
 *
 * - One migrator at a time: an expiring lock row is inserted with `INSERT IGNORE`, so only
 *   one concurrent request wins. A stale lock (older than LOCK_SECONDS) is removed first.
 * - Each step is applied, its tables are verified to exist, and only then is
 *   `webhook_craft_db_version` raised. A failure leaves the previous version recorded, so
 *   the next attempt repeats the step.
 * - A database newer than this code is never touched, and callers fail closed for
 *   persistence and delivery until the schema is current.
 */
final class Migrator {

	public const VERSION_OPTION = 'webhook_craft_db_version';
	public const LOCK_OPTION    = 'webhook_craft_migration_lock';
	public const LOCK_SECONDS   = 300;

	public const CURRENT  = 'current';
	public const PENDING  = 'pending';
	public const NEWER    = 'newer';
	public const MIGRATED = 'migrated';
	public const LOCKED   = 'locked';
	public const FAILED   = 'failed';

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb  Database.
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct( private readonly \wpdb $wpdb, private readonly ClockInterface $clock ) {
	}

	/**
	 * Recorded schema version; 0 when nothing is installed.
	 */
	public function installed_version(): int {
		$value = get_option( self::VERSION_OPTION, '0' );

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Whether the schema is current, pending or newer than this code.
	 */
	public function status(): string {
		$installed = $this->installed_version();

		if ( $installed > Schema::VERSION ) {
			return self::NEWER;
		}

		return Schema::VERSION === $installed ? self::CURRENT : self::PENDING;
	}

	/**
	 * Applies pending migrations.
	 *
	 * @return string CURRENT, MIGRATED, NEWER, LOCKED or FAILED.
	 */
	public function migrate(): string {
		$status = $this->status();
		if ( self::PENDING !== $status ) {
			return $status;
		}

		if ( ! $this->acquire_lock() ) {
			return self::LOCKED;
		}

		try {
			require_once trailingslashit( ABSPATH ) . 'wp-admin/includes/upgrade.php';

			for ( $version = $this->installed_version() + 1; $version <= Schema::VERSION; ++$version ) {
				if ( ! $this->apply( $version ) ) {
					return self::FAILED;
				}

				update_option( self::VERSION_OPTION, (string) $version, true );
			}
		} finally {
			$this->release_lock();
		}

		return self::MIGRATED;
	}

	/**
	 * Applies one migration and verifies its tables.
	 *
	 * @param int $version Migration version.
	 */
	private function apply( int $version ): bool {
		$statements = Schema::migration( $version, $this->wpdb->prefix, $this->wpdb->get_charset_collate() );
		if ( array() === $statements ) {
			return false;
		}

		dbDelta( $statements );

		foreach ( Schema::tables_by_version()[ $version ] ?? array() as $table ) {
			if ( ! $this->table_exists( $this->wpdb->prefix . $table ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private function table_exists( string $table ): bool {
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		return $table === $found;
	}

	/**
	 * Inserts the lock row; removes a stale one first.
	 */
	private function acquire_lock(): bool {
		$wpdb = $this->wpdb;
		$now  = $this->clock->now()->getTimestamp();

		$wpdb->query(
			(string) $wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d',
				$wpdb->options,
				self::LOCK_OPTION,
				$now
			)
		);

		$inserted = $wpdb->query(
			(string) $wpdb->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$wpdb->options,
				self::LOCK_OPTION,
				(string) ( $now + self::LOCK_SECONDS )
			)
		);

		return 1 === $inserted;
	}

	/**
	 * Removes the lock row.
	 */
	private function release_lock(): void {
		$this->wpdb->delete( $this->wpdb->options, array( 'option_name' => self::LOCK_OPTION ), array( '%s' ) );
	}
}
