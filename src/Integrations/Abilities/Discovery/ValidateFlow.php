<?php
/**
 * The validate-flow tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/validate-flow`: the issues of a candidate definition against this site's
 * catalog, from the same validator that publishing uses (FlowLifecycle::issues()). It saves
 * nothing and sends nothing; a valid definition is not published or enabled.
 */
final class ValidateFlow extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'validate-flow';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Validate a flow definition', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Checks a Webhook Craft flow definition (schema version 1, sent as JSON text) against this site, exactly as publishing would, and returns each issue as a stable code and a JSON pointer. Saves nothing, publishes nothing and sends nothing.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input( array( 'definition_json' => Schemas::json_text( __( 'The flow definition as JSON text.', 'webhook-craft' ) ) ), array( 'definition_json' ) );
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			array(
				'valid'  => array( 'type' => 'boolean' ),
				'errors' => Schemas::errors(),
			)
		);
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>
	 */
	public function execute( array $input, RestServices $services ): array {
		$errors = $services->lifecycle->issues( is_string( $input['definition_json'] ?? null ) ? $input['definition_json'] : '' );

		return array(
			'valid'  => array() === $errors,
			'errors' => OutputPolicy::issues( $errors ),
		);
	}
}
