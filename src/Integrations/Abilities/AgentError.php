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
 * that holds no input, and an HTTP status for the REST channel. The message names the code,
 * because an MCP client receives only the message (ADR-0031).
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
			/* translators: %s: error code, such as webhook_craft_agent_rate_limited. */
			sprintf( __( 'The Webhook Craft agent tool could not complete the request (%s).', 'webhook-craft' ), $code ),
			array( 'status' => $status )
		);
	}

	/**
	 * A failure of a shared service as the error the REST API gives for it: its stable code
	 * and status, without the details.
	 *
	 * @param \Throwable $failure Failure.
	 */
	public static function from( \Throwable $failure ): WP_Error {
		$error  = \WPVibes\WebhookCraft\Rest\RestResponse::from( $failure );
		$data   = $error->get_error_data();
		$status = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 500;

		return self::of( (string) $error->get_error_code(), $status );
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
