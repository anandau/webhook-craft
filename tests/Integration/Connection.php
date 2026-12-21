<?php
/**
 * A second database connection for integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

/**
 * Its own connection to the integration site's database, for concurrency tests (session
 * locks, competing transactions), with optional injected failures: a query matching one of
 * `$fail` is not sent and returns false with an error, as `wpdb` does for a failed query.
 */
final class Connection extends \wpdb {

	/**
	 * Patterns of queries that fail.
	 *
	 * @var list<string>
	 */
	public array $fail = array();

	/**
	 * Callbacks run once, just before the first query matching their pattern is sent: a way to
	 * make another connection act in the middle of an operation.
	 *
	 * @var array<string, callable(): void>
	 */
	public array $before = array();

	/**
	 * Every query sent or refused, in order.
	 *
	 * @var list<string>
	 */
	public array $queries = array();

	/**
	 * A new connection with the site's table prefix and errors kept out of test output.
	 */
	public static function open(): self {
		global $wpdb;

		$connection = new self( (string) constant( 'DB_USER' ), (string) constant( 'DB_PASSWORD' ), (string) constant( 'DB_NAME' ), (string) constant( 'DB_HOST' ) );
		$connection->set_prefix( $wpdb->base_prefix );
		$connection->suppress_errors( true );

		return $connection;
	}

	/**
	 * Runs a query unless it matches an injected failure.
	 *
	 * @param string $query Query.
	 * @return int|bool
	 */
	public function query( $query ) {
		$this->queries[] = (string) $query;

		foreach ( $this->before as $pattern => $callback ) {
			if ( 1 === preg_match( $pattern, (string) $query ) ) {
				unset( $this->before[ $pattern ] );
				$callback();
			}
		}

		foreach ( $this->fail as $pattern ) {
			if ( 1 === preg_match( $pattern, (string) $query ) ) {
				$this->flush();
				$this->last_query = (string) $query;
				$this->last_error = 'injected failure';

				return false;
			}
		}

		return parent::query( $query );
	}

	/**
	 * Replaces the session with a new one, as wpdb does when it reconnects after the server
	 * went away and then replays the statement: the old session's transaction and locks end.
	 */
	public function reconnect(): void {
		$this->close();
		$this->db_connect( false );
		$this->suppress_errors( true );
	}

	/**
	 * The connection's MySQL ID.
	 */
	public function id(): int {
		return (int) $this->get_var( 'SELECT CONNECTION_ID()' );
	}
}
