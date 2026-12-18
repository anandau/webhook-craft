<?php
/**
 * Dispatch health record.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * A safe diagnostic when an event could not be written to the outbox at all (ARCHITECTURE.md
 * §11.2 step 2): a failure count, the last stable error code and its UTC time, kept in a
 * non-autoloaded option. No event data, URL or message text is stored.
 */
final class DispatchHealth {

	public const OPTION = 'webhook_craft_dispatch_health';

	/**
	 * Records a failure.
	 *
	 * @param string $code Stable `webhook_craft_*` code.
	 */
	public function record( string $code ): void {
		$current = self::read();

		update_option(
			self::OPTION,
			array(
				'failures'  => $current['failures'] + 1,
				'last_code' => 1 === preg_match( '/^webhook_craft_[a-z0-9_]+\z/', $code ) ? $code : 'webhook_craft_dispatch_failed',
				'last_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			false
		);
	}

	/**
	 * The recorded failures.
	 *
	 * @return array{failures: int, last_code: string|null, last_at: string|null}
	 */
	public static function read(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'failures'  => isset( $stored['failures'] ) && is_int( $stored['failures'] ) ? $stored['failures'] : 0,
			'last_code' => isset( $stored['last_code'] ) && is_string( $stored['last_code'] ) ? $stored['last_code'] : null,
			'last_at'   => isset( $stored['last_at'] ) && is_string( $stored['last_at'] ) ? $stored['last_at'] : null,
		);
	}
}
