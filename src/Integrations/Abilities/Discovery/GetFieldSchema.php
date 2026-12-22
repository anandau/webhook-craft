<?php
/**
 * The get-field-schema tool.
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
 * `webhook-craft/get-field-schema`: the fields a trigger's providers offer, with type,
 * nullability and sensitivity. The catalog holds only the fields the plugin exposes; no
 * metadata, option or protected value is introspected (ARCHITECTURE.md §6, §21.1).
 */
final class GetFieldSchema extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'get-field-schema';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Get the fields of a trigger', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Lists the fields a Webhook Craft flow can use for a trigger, optionally for one of its providers: each field ID, type, whether it can be null, and whether it holds personal data. Use the field IDs exactly as listed. Reads the catalog only.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'trigger'  => Schemas::id( __( 'Trigger ID, such as wp.post.published.', 'webhook-craft' ) ),
				'provider' => Schemas::id( __( 'Only this provider of the trigger.', 'webhook-craft' ) ),
			),
			array( 'trigger' )
		);
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			array(
				'trigger' => array( 'type' => 'string' ),
				'fields'  => Schemas::objects(),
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

		$only = is_string( $input['provider'] ?? null ) ? $input['provider'] : null;
		if ( null !== $only && ! in_array( $only, $trigger->provider_ids(), true ) ) {
			return AgentError::of( 'webhook_craft_provider_not_in_scope', 404 );
		}

		$fields = array();
		foreach ( $services->catalog->to_array()['providers'] as $provider ) {
			$id = $provider['id'] ?? null;
			if ( ! in_array( $id, $trigger->provider_ids(), true ) || ( null !== $only && $only !== $id ) ) {
				continue;
			}
			foreach ( is_array( $provider['fields'] ?? null ) ? $provider['fields'] : array() as $field ) {
				$fields[] = array( 'provider' => $id ) + $field;
			}
		}

		return array(
			'trigger' => $trigger_id,
			'fields'  => $fields,
		);
	}
}
