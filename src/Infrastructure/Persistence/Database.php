<?php
/**
 * Checked database results.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * Turns `wpdb` error returns into `webhook_craft_database_error`, so a failed query is never
 * mistaken for an empty result, zero rows or a stale lock.
 *
 * `wpdb` clears `last_error` at the start of every query, so it describes the query that
 * just ran. Pass the call itself as the argument: it runs before the check.
 */
final class Database {

	public const ERROR = 'webhook_craft_database_error';

	/**
	 * The result of a read (`get_var`, `get_row`, `get_col`, `get_results`).
	 *
	 * @template T
	 * @param \wpdb $wpdb   Database that ran the read.
	 * @param mixed $result Its result.
	 * @return mixed
	 * @phpstan-param T $result
	 * @phpstan-return T
	 * @throws PersistenceException When the read failed.
	 */
	public static function read( \wpdb $wpdb, mixed $result ): mixed {
		if ( '' !== $wpdb->last_error ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return $result;
	}

	/**
	 * The affected-row count of a write or statement (`query`, `insert`, `update`, `delete`).
	 *
	 * @param \wpdb    $wpdb   Database that ran it.
	 * @param int|bool $result Its result.
	 * @throws PersistenceException When it failed.
	 */
	public static function rows( \wpdb $wpdb, int|bool $result ): int {
		if ( false === $result || '' !== $wpdb->last_error ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return true === $result ? 0 : $result;
	}

	/**
	 * A non-negative integer read with `get_var`, such as a count or an aggregate.
	 *
	 * @param \wpdb $wpdb   Database that ran the read.
	 * @param mixed $result Its result.
	 * @throws PersistenceException When the read failed or did not return a non-negative integer.
	 */
	public static function count( \wpdb $wpdb, mixed $result ): int {
		$value = self::read( $wpdb, $result );
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,17})$/D', $value ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return (int) $value;
	}
}
