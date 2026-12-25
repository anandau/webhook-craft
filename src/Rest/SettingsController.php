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
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Application\Settings\AiSettings;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Integrations\Ai\AiAvailability;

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
		return new WP_REST_Response( $this->services->control->state() + DataSettings::state() + AgentSettings::state() + array( 'ai_assistant' => AiAvailability::summary() ) );
	}

	/**
	 * `PATCH /settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response {
		$paused    = $request->get_param( 'paused' );
		$waiting   = $request->get_param( 'waiting' );
		$retention = $request->get_param( 'retention_days' );
		$delete    = $request->get_param( 'delete_data_on_uninstall' );
		$retention = is_int( $retention ) ? $retention : null;
		$agents    = self::agent_changes( $request->get_param( 'agent_access' ) );

		// Every check before any write: an invalid retention changes nothing else.
		DataSettings::check( $retention );
		AgentSettings::check( $agents );

		$this->services->control->apply(
			is_bool( $paused ) ? $paused : null,
			true === $request->get_param( 'acknowledge_resume' ),
			true === $request->get_param( 'record_origin' ),
			is_string( $waiting ) ? $waiting : null
		);

		DataSettings::save( $retention, is_bool( $delete ) ? $delete : null );
		AgentSettings::save( $agents );
		$ai = $request->get_param( 'ai_assistant' );
		AiSettings::save( is_bool( $ai ) ? $ai : null );

		// The change is made: the answer reads only settings, and a waiting count that cannot
		// be read is null rather than a failure (ADR-0020 §3).
		return new WP_REST_Response( $this->services->control->state( true ) + DataSettings::state() + AgentSettings::state() + array( 'ai_assistant' => AiAvailability::summary() ) );
	}

	/**
	 * The agent switches a request changes, by group.
	 *
	 * @param mixed $param The `agent_access` parameter.
	 * @return array<string, bool>
	 */
	private static function agent_changes( mixed $param ): array {
		$changes = array();
		foreach ( is_array( $param ) ? $param : array() as $group => $on ) {
			if ( is_string( $group ) && is_bool( $on ) ) {
				$changes[ $group ] = $on;
			}
		}

		return $changes;
	}
}
