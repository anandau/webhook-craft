<?php
/**
 * The list-triggers tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/list-triggers`: the triggers this site offers, from the catalog that
 * `GET /catalog` serves, and the known triggers that are unavailable with the reason.
 */
final class ListTriggers extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'list-triggers';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'List Webhook Craft triggers', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Lists the events a Webhook Craft flow can start from on this site, with the data providers each one offers and its options. Optionally only the triggers that offer one provider. Reads the catalog only.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input( array( 'provider' => Schemas::id( __( 'Only triggers that offer this provider ID, such as order.', 'webhook-craft' ) ) ) );
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			array(
				'triggers'    => Schemas::objects(),
				'unavailable' => Schemas::objects(),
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
		$provider = is_string( $input['provider'] ?? null ) ? $input['provider'] : null;
		$triggers = array();
		foreach ( $services->catalog->to_array()['triggers'] as $trigger ) {
			$providers = is_array( $trigger['providers'] ?? null ) ? $trigger['providers'] : array();
			if ( null === $provider || in_array( $provider, $providers, true ) ) {
				$triggers[] = $trigger;
			}
		}

		return array(
			'triggers'    => $triggers,
			'unavailable' => $services->catalog->unavailable_triggers(),
		);
	}
}
