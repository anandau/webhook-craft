<?php
/**
 * Schema migrator.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * Applies the ordered schema migrations (ARCHITECTURE.md §15; ADR-0015).
 *
 * - One migrator at a time: a database session lock (`GET_LOCK`), named for this database
 *   and table prefix, is held for the whole run. The server releases it when the connection
 *   ends, it never expires while its owner is alive, and only its owner can release it, so
 *   a slow migrator can neither be overtaken nor release a successor's lock.
 * - Under the lock, the stored version is read again from the database, not the cache.
 * - Each step is applied, then every table is checked against `Schema::expected()` (engine,
 *   column types and attributes, full-column indexes, binary cipher columns). Only then is
 *   `webhook_craft_db_version` raised, by a write guarded on this session still holding the
 *   lock and on the previous version, and read back. Lock ownership is also checked before
 *   each step, because a reconnected session no longer holds it. Any failure stops the run with the previous version recorded, so
 *   the next attempt repeats the step.
 * - A database newer than this code is never touched, and callers fail closed for
 *   persistence and delivery until the schema is current.
 */
final class Migrator {

	public const VERSION_OPTION = 'webhook_craft_db_version';

	public const CURRENT  = 'current';
	public const PENDING  = 'pending';
	public const NEWER    = 'newer';
	public const UNKNOWN  = 'unknown';
	public const MIGRATED = 'migrated';
	public const LOCKED   = 'locked';
	public const FAILED   = 'failed';

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database.
	 */
	public function __construct( private readonly \wpdb $wpdb ) {
	}

	/**
	 * Recorded schema version (cached option); 0 when nothing is installed, null when the
	 * stored value is not a version.
	 */
	public function installed_version(): ?int {
		return self::version( get_option( self::VERSION_OPTION, '0' ) );
	}

	/**
	 * Whether the schema is current, pending, newer than this code, or unknown.
	 */
	public function status(): string {
		return self::status_of( $this->installed_version() );
	}

	/**
	 * Applies pending migrations.
	 *
	 * @return string CURRENT, MIGRATED, NEWER, UNKNOWN, LOCKED or FAILED.
	 */
	public function migrate(): string {
		$status = $this->status();
		if ( self::PENDING !== $status ) {
			return $status;
		}

		try {
			$lock = $this->lock_name();
			if ( ! $this->acquire( $lock ) ) {
				return self::LOCKED;
			}
		} catch ( PersistenceException ) {
			return self::FAILED;
		}

		try {
			return $this->run( $lock );
		} catch ( PersistenceException ) {
			return self::FAILED;
		} finally {
			$this->release( $lock );
		}
	}

	/**
	 * Applies every pending step while holding the lock.
	 *
	 * The lock belongs to a database session. If wpdb reconnects (and replays a statement)
	 * during a step, the new session does not hold it and another migrator may start, so
	 * ownership is checked before each step and the version write itself is guarded on it.
	 *
	 * @param string $lock Lock name.
	 * @throws PersistenceException When a query fails.
	 */
	private function run( string $lock ): string {
		$installed = $this->stored_version();
		$status    = self::status_of( $installed );
		if ( self::PENDING !== $status || null === $installed ) {
			// Another migrator finished first, or the stored value changed under us.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::VERSION_OPTION, 'options' );

			return self::PENDING === $status ? self::FAILED : $status;
		}

		require_once trailingslashit( ABSPATH ) . 'wp-admin/includes/upgrade.php';

		for ( $version = $installed + 1; $version <= Schema::VERSION; ++$version ) {
			$statements = Schema::migration( $version, $this->wpdb->prefix, $this->wpdb->get_charset_collate() );
			if ( array() === $statements || ! $this->owns( $lock ) ) {
				return self::FAILED;
			}

			dbDelta( $statements );

			if ( ! $this->verify( $version ) || ! $this->advance( $lock, $version - 1, $version ) ) {
				return self::FAILED;
			}
		}

		return self::MIGRATED;
	}

	/**
	 * Records a new version, only if this session still holds the lock and the stored version
	 * is still the previous one, then reads it back.
	 *
	 * @param string $lock     Lock name.
	 * @param int    $previous Version the step started from.
	 * @param int    $version  Version just applied.
	 * @throws PersistenceException When a query fails.
	 */
	private function advance( string $lock, int $previous, int $version ): bool {
		$wpdb    = $this->wpdb;
		$updated = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()',
					$wpdb->options,
					(string) $version,
					self::VERSION_OPTION,
					(string) $previous,
					$lock
				)
			)
		);

		if ( 0 === $updated && 0 === $previous ) {
			// First install: no version row yet. INSERT IGNORE adds nothing if one appeared.
			$updated = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						"INSERT IGNORE INTO %i (option_name, option_value, autoload) SELECT %s, %s, 'on' FROM DUAL WHERE IS_USED_LOCK(%s) = CONNECTION_ID()",
						$wpdb->options,
						self::VERSION_OPTION,
						(string) $version,
						$lock
					)
				)
			);
		}

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::VERSION_OPTION, 'options' );

		return 1 === $updated && $this->stored_version() === $version;
	}

	/**
	 * Whether this session holds the lock.
	 *
	 * @param string $lock Lock name.
	 * @throws PersistenceException When the query fails.
	 */
	private function owns( string $lock ): bool {
		$wpdb = $this->wpdb;

		return '1' === Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) );
	}

	/**
	 * Whether every table that exists from this version on has its expected structure.
	 *
	 * Only the current version's structure is known, so intermediate steps check that their
	 * tables exist and use InnoDB, and the last step checks everything.
	 *
	 * @param int $version Migration version just applied.
	 * @throws PersistenceException When a query fails.
	 */
	private function verify( int $version ): bool {
		$expected = Schema::expected();

		foreach ( Schema::tables_by_version() as $since => $tables ) {
			if ( $since > $version ) {
				continue;
			}

			foreach ( $tables as $table ) {
				if ( ! $this->is_innodb( $this->wpdb->prefix . $table ) ) {
					return false;
				}

				if ( Schema::VERSION === $version && ( ! isset( $expected[ $table ] ) || ! $this->matches( $this->wpdb->prefix . $table, $expected[ $table ] ) ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether a table exists and uses InnoDB.
	 *
	 * @param string $table Full table name.
	 * @throws PersistenceException When the query fails.
	 */
	private function is_innodb( string $table ): bool {
		$wpdb   = $this->wpdb;
		$engine = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ) );

		return is_string( $engine ) && 0 === strcasecmp( $engine, 'InnoDB' );
	}

	/**
	 * Whether a table has the expected columns, binary cipher columns and indexes.
	 *
	 * @param string $table    Full table name.
	 * @param array  $expected Structure, from Schema::expected().
	 * @phpstan-param array{columns: array<string, array{type: string, length: int|null, unsigned: bool, nullable: bool, auto_increment: bool}>, binary: list<string>, indexes: array<string, array{unique: bool, columns: list<string>}>} $expected
	 * @throws PersistenceException When a query fails.
	 */
	private function matches( string $table, array $expected ): bool {
		$wpdb    = $this->wpdb;
		$columns = array();
		foreach ( (array) Database::read( $wpdb, $wpdb->get_results( $wpdb->prepare( 'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_MAXIMUM_LENGTH AS length, COLUMN_TYPE AS column_type, IS_NULLABLE AS nullable, EXTRA AS extra, COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ), ARRAY_A ) ) as $row ) {
			if ( is_array( $row ) ) {
				$columns[ (string) $row['name'] ] = $row;
			}
		}

		foreach ( $expected['columns'] as $name => $column ) {
			$actual = $columns[ $name ] ?? null;
			if ( null === $actual
				|| strtolower( (string) $actual['type'] ) !== $column['type']
				|| ( null !== $column['length'] && (string) $column['length'] !== (string) $actual['length'] )
				|| str_contains( strtolower( (string) $actual['column_type'] ), 'unsigned' ) !== $column['unsigned']
				|| ( 'YES' === (string) $actual['nullable'] ) !== $column['nullable']
				|| str_contains( strtolower( (string) $actual['extra'] ), 'auto_increment' ) !== $column['auto_increment']
			) {
				return false;
			}
		}

		foreach ( $expected['binary'] as $name ) {
			if ( 'ascii_bin' !== (string) ( $columns[ $name ]['collation'] ?? '' ) ) {
				return false;
			}
		}

		$indexes = array();
		foreach ( (array) Database::read( $wpdb, $wpdb->get_results( $wpdb->prepare( 'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS col, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME, SEQ_IN_INDEX', $table ), ARRAY_A ) ) as $row ) {
			if ( is_array( $row ) ) {
				$name                          = (string) $row['name'];
				$indexes[ $name ]['unique']    = '0' === (string) $row['non_unique'];
				$indexes[ $name ]['columns'][] = (string) $row['col'];
				$indexes[ $name ]['prefix']    = ( $indexes[ $name ]['prefix'] ?? false ) || null !== $row['sub_part'];
			}
		}

		foreach ( $expected['indexes'] as $name => $index ) {
			if ( ! isset( $indexes[ $name ] ) || $indexes[ $name ]['unique'] !== $index['unique'] || $indexes[ $name ]['columns'] !== $index['columns'] || $indexes[ $name ]['prefix'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The stored version, read from the database rather than the cache; 0 when absent, null
	 * when the stored value is not a version.
	 *
	 * @throws PersistenceException When the query fails.
	 */
	private function stored_version(): ?int {
		$wpdb  = $this->wpdb;
		$value = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::VERSION_OPTION ) ) );

		return self::version( $value ?? '0' );
	}

	/**
	 * The session lock name for this database and table prefix (at most 64 characters).
	 *
	 * @throws PersistenceException When the query fails.
	 */
	private function lock_name(): string {
		$wpdb = $this->wpdb;
		$name = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT('webhook_craft_migrate_', LEFT(SHA2(CONCAT(DATABASE(), '.', %s), 256), 32))", $wpdb->prefix ) ) );
		if ( ! is_string( $name ) || '' === $name ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return $name;
	}

	/**
	 * Takes the session lock without waiting.
	 *
	 * @param string $lock Lock name.
	 * @throws PersistenceException When the query fails.
	 */
	private function acquire( string $lock ): bool {
		$wpdb = $this->wpdb;

		return '1' === Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
	}

	/**
	 * Releases the session lock; a no-op unless this connection holds it.
	 *
	 * @param string $lock Lock name.
	 */
	private function release( string $lock ): void {
		$wpdb = $this->wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}

	/**
	 * A stored version value as an integer.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function version( mixed $value ): ?int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}

		return is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,8})$/D', $value ) ? (int) $value : null;
	}

	/**
	 * The status for a version.
	 *
	 * @param int|null $installed Version, or null when unreadable.
	 */
	private static function status_of( ?int $installed ): string {
		if ( null === $installed ) {
			return self::UNKNOWN;
		}

		if ( $installed > Schema::VERSION ) {
			return self::NEWER;
		}

		return Schema::VERSION === $installed ? self::CURRENT : self::PENDING;
	}
}
