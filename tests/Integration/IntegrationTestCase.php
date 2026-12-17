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
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Gives each test a current schema and empty plugin tables, and synthetic keys only: never
 * the site's configured master key.
 */
abstract class IntegrationTestCase extends TestCase {

	/**
	 * Ensures the schema is current and empties the plugin's tables.
	 */
	protected function setUp(): void {
		parent::setUp();

		$migrator = new Migrator( self::wpdb(), new FixedClock() );
		self::assertContains( $migrator->migrate(), array( Migrator::CURRENT, Migrator::MIGRATED ) );

		foreach ( Schema::tables_by_version() as $tables ) {
			foreach ( $tables as $table ) {
				self::wpdb()->query( (string) self::wpdb()->prepare( 'TRUNCATE TABLE %i', self::wpdb()->prefix . $table ) );
			}
		}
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
