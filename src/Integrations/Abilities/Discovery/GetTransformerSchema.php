<?php
/**
 * The get-transformer-schema tool.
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
 * `webhook-craft/get-transformer-schema`: one transformer's full definition, with its options
 * schema and its synthetic examples.
 */
final class GetTransformerSchema extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'get-transformer-schema';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Get a transformer definition', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Gets one Webhook Craft transformer: its options schema, the value types it accepts and returns, how it treats a missing value, and examples with synthetic values. Reads the catalog only.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input( array( 'id' => Schemas::id( __( 'Transformer ID, such as text.trim.', 'webhook-craft' ) ) ), array( 'id' ) );
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output( array( 'transformer' => array( 'type' => 'object' ) ) );
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$id = is_string( $input['id'] ?? null ) ? $input['id'] : '';
		foreach ( $services->catalog->to_array()['transformers'] as $transformer ) {
			if ( ( $transformer['id'] ?? null ) === $id ) {
				return array( 'transformer' => $transformer );
			}
		}

		return AgentError::of( 'webhook_craft_unknown_transformer', 404 );
	}
}
