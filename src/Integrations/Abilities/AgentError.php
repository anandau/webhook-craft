<?php
/**
 * Agent tool errors.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities;

use WP_Error;

/**
 * A refusal or failure an agent tool returns: a stable code, a generic translated message
 * that holds no input, and an HTTP status for the REST channel.
 */
final class AgentError {

	/**
	 * The error.
	 *
	 * @param string $code   Stable code.
	 * @param int    $status HTTP status.
	 */
	public static function of( string $code, int $status ): WP_Error {
		return new WP_Error(
			$code,
			__( 'The Webhook Craft agent tool could not complete the request. The error code says why.', 'webhook-craft' ),
			array( 'status' => $status )
		);
	}

	/**
	 * A stable code from a failure, or a generic one when its message is not a stable code.
	 *
	 * @param \Throwable $failure  Failure.
	 * @param string     $fallback Code used otherwise.
	 */
	public static function code( \Throwable $failure, string $fallback ): string {
		$message = $failure->getMessage();

		return 1 === preg_match( '/^webhook_craft_[a-z0-9_]+\z/', $message ) ? $message : $fallback;
	}
}
