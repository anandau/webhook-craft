<?php
/**
 * AI assistant REST controller.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Closure;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Integrations\Ai\AiAvailability;
use WPVibes\WebhookCraft\Integrations\Ai\AiFailure;
use WPVibes\WebhookCraft\Integrations\Ai\ProposeFlow;

/**
 * `POST /ai/proposals` (ADR-0032 §5): asks for a proposal and returns it. It never writes a
 * flow. The route needs the flow and settings capabilities (administrators by default, D94);
 * this controller also needs the assistant to be ready.
 */
final class AssistantController {

	/**
	 * Constructor.
	 *
	 * @param Closure $availability `fn (): string`, an AiAvailability state.
	 * @param Closure $assistant    `fn (): ProposeFlow`.
	 */
	public function __construct( private readonly Closure $availability, private readonly Closure $assistant ) {
	}

	/**
	 * Asks for a proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function propose( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$state = ( $this->availability )();
		if ( AiAvailability::READY !== $state ) {
			return new WP_Error(
				AiFailure::UNAVAILABLE,
				__( 'The AI assistant is not available.', 'webhook-craft' ),
				array(
					'status' => 503,
					'state'  => is_string( $state ) ? $state : AiAvailability::UNSUPPORTED_WORDPRESS,
				)
			);
		}

		$assistant = ( $this->assistant )();
		if ( ! $assistant instanceof ProposeFlow ) {
			return RestResponse::error( 'webhook_craft_internal_error', 500 );
		}

		$flow = $request->get_param( 'flow_id' );
		$lock = $request->get_param( 'lock_version' );
		$path = $request->get_param( 'path' );

		try {
			$proposal = $assistant->propose(
				get_current_user_id(),
				(string) $request->get_param( 'text' ),
				(string) $request->get_param( 'target' ),
				is_int( $flow ) ? $flow : null,
				is_int( $lock ) ? $lock : null,
				is_string( $path ) ? $path : null
			);
		} catch ( AiFailure $failure ) {
			return RestResponse::error( $failure->getMessage(), $failure->status() );
		}

		return new WP_REST_Response( $proposal );
	}
}
