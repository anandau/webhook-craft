<?php
/**
 * The list-providers tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WP_Error;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/list-providers`: the data providers a trigger offers, without their fields
 * (`get-field-schema` lists those).
 */
final class ListProviders extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'list-providers';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'List the data providers of a trigger', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Lists the data providers a Webhook Craft trigger offers, such as the order or the post, with how many fields each has. Reads the catalog only.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input( array( 'trigger' => Schemas::id( __( 'Trigger ID, such as wp.post.published.', 'webhook-craft' ) ) ), array( 'trigger' ) );
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			array(
				'trigger'   => array( 'type' => 'string' ),
				'providers' => Schemas::objects(),
			)
		);
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$trigger_id = is_string( $input['trigger'] ?? null ) ? $input['trigger'] : '';
		$trigger    = $services->catalog->trigger( $trigger_id );
		if ( null === $trigger ) {
			return AgentError::of( 'webhook_craft_trigger_unavailable', 404 );
		}

		$providers = array();
		foreach ( $services->catalog->to_array()['providers'] as $provider ) {
			if ( in_array( $provider['id'] ?? null, $trigger->provider_ids(), true ) ) {
				$providers[] = array(
					'id'          => $provider['id'],
					'label'       => $provider['label'] ?? '',
					'version'     => $provider['version'] ?? '',
					'field_count' => is_array( $provider['fields'] ?? null ) ? count( $provider['fields'] ) : 0,
				);
			}
		}

		return array(
			'trigger'   => $trigger_id,
			'providers' => $providers,
		);
	}
}
