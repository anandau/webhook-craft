<?php
/**
 * Base class for WordPress integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;

/**
 * Gives each test a current schema and empty plugin tables, and synthetic keys only: never
 * the site's configured master key.
 */
abstract class IntegrationTestCase extends TestCase {

	/**
	 * Extra connections opened by the test, closed after it.
	 *
	 * @var list<Connection>
	 */
	private array $connections = array();

	/**
	 * Ensures the schema is current and empties the plugin's tables.
	 */
	protected function setUp(): void {
		parent::setUp();

		$migrator = new Migrator( self::wpdb() );
		self::assertContains( $migrator->migrate(), array( Migrator::CURRENT, Migrator::MIGRATED ) );

		foreach ( Schema::tables_by_version() as $tables ) {
			foreach ( $tables as $table ) {
				self::wpdb()->query( (string) self::wpdb()->prepare( 'TRUNCATE TABLE %i', self::wpdb()->prefix . $table ) );
			}
		}
	}

	/**
	 * Closes the test's extra connections.
	 */
	protected function tearDown(): void {
		foreach ( $this->connections as $connection ) {
			$connection->close();
		}

		$this->connections = array();
		parent::tearDown();
	}

	/**
	 * A second connection to the integration database, closed after the test.
	 *
	 * @param string[] $fail Patterns of queries that fail.
	 */
	protected function connection( array $fail = array() ): Connection {
		$connection          = Connection::open();
		$connection->fail    = array_values( $fail );
		$this->connections[] = $connection;

		return $connection;
	}

	/**
	 * The stable code of a failure.
	 *
	 * @param callable $callback Callback expected to throw.
	 */
	protected static function code_of( callable $callback ): string {
		try {
			$callback();
		} catch ( \Throwable $e ) {
			return $e->getMessage();
		}

		self::fail( 'Expected a failure.' );
	}

	/**
	 * One column of one row, read on the site's own connection.
	 *
	 * @param string $table  Table constant.
	 * @param string $column Column.
	 * @param int    $id     Row ID.
	 */
	protected static function value( string $table, string $column, int $id ): ?string {
		$value = self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT %i FROM %i WHERE id = %d', $column, self::wpdb()->prefix . $table, $id ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * The WordPress database.
	 */
	protected static function wpdb(): \wpdb {
		global $wpdb;

		return $wpdb;
	}

	/**
	 * A random base64 master key.
	 */
	protected static function key(): string {
		return sodium_bin2base64( random_bytes( 32 ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * A vault over synthetic keys.
	 *
	 * @param string|null $current  Current key; a fresh one when omitted.
	 * @param string|null $previous Previous key.
	 */
	protected static function vault( ?string $current = null, ?string $previous = null ): Vault {
		return new Vault( new MasterKeyring( $current ?? self::key(), $previous ) );
	}

	/**
	 * Every value stored in a plugin table's column, for at-rest checks.
	 *
	 * @param string $table  Table constant.
	 * @param string $column Column.
	 * @return list<string>
	 */
	protected static function column( string $table, string $column ): array {
		$values = self::wpdb()->get_col( self::wpdb()->prepare( 'SELECT %i FROM %i', $column, self::wpdb()->prefix . $table ) );

		return array_values( array_map( 'strval', $values ) );
	}
}
