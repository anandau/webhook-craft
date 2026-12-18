<?php
/**
 * Settings routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use WP_REST_Request;
use WP_REST_Response;

/**
 * `/settings` (ARCHITECTURE.md §11.2, §12, §13, §15; D36; ADR-0020): the global pause, the
 * resume acknowledgement after a reactivation, and the recorded site origin. Releasing held
 * work needs a choice for the deliveries that waited (`SendControl`).
 */
final class SettingsController {

	/**
	 * Constructor.
	 *
	 * @param RestServices $services Services.
	 */
	public function __construct( private readonly RestServices $services ) {
	}

	/**
	 * `GET /settings`.
	 */
	public function get(): WP_REST_Response {
		return new WP_REST_Response( $this->services->control->state() );
	}

	/**
	 * `PATCH /settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response {
		$paused  = $request->get_param( 'paused' );
		$waiting = $request->get_param( 'waiting' );

		$this->services->control->apply(
			is_bool( $paused ) ? $paused : null,
			true === $request->get_param( 'acknowledge_resume' ),
			true === $request->get_param( 'record_origin' ),
			is_string( $waiting ) ? $waiting : null
		);

		// The change is made: the answer reads only settings, and a waiting count that cannot
		// be read is null rather than a failure (ADR-0020 §3).
		return new WP_REST_Response( $this->services->control->state( true ) );
	}
}
