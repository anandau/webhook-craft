<?php
/**
 * WordPress Abilities API adapter.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities;

use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\GetFieldSchema;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\GetTransformerSchema;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\ListProviders;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\ListTransformers;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\ListTriggers;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\PreviewPayload;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\TransformData;
use WPVibes\WebhookCraft\Integrations\Abilities\Discovery\ValidateFlow;

/**
 * Registers the agent tools with the WordPress Abilities API (WordPress 6.9 and later;
 * docs/PHASE_6_PLAN.md; ADR-0029).
 *
 * - Feature-detected: on WordPress without the API nothing is hooked, and the plugin works as
 *   before.
 * - A tool is registered only while its group's switch is on (D79). With every switch off,
 *   neither the `webhook-craft` category nor any tool exists.
 * - Each tool sets `meta.show_in_rest`, and never `meta.public`, which would also offer it to
 *   other channels. The annotations say it only reads, changes nothing and can be repeated.
 * - Permission and execution go through AbilityRunner, so REST, MCP and direct calls get the
 *   same checks, quota and audit.
 */
final class AbilitiesAdapter {

	public const NAMESPACE = 'webhook-craft';

	public const CATEGORY = 'webhook-craft';

	/**
	 * Constructor.
	 *
	 * @param AbilityRunner $runner Permission, quota and audit.
	 */
	public function __construct( private readonly AbilityRunner $runner ) {
	}

	/**
	 * Every tool the plugin has.
	 *
	 * @return list<AbilityInterface>
	 */
	public static function abilities(): array {
		return array(
			new ListTriggers(),
			new ListProviders(),
			new GetFieldSchema(),
			new ListTransformers(),
			new GetTransformerSchema(),
			new ValidateFlow(),
			new TransformData(),
			new PreviewPayload(),
		);
	}

	/**
	 * Hooks registration, when this WordPress has the Abilities API.
	 */
	public function hook(): void {
		if ( ! AgentSettings::api_available() ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the category, while any group is on.
	 */
	public function register_category(): void {
		// WordPress 6.9 added these functions; the plugin supports 6.6 (D82).
		if ( ! function_exists( 'wp_has_ability_category' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		if ( ! AgentSettings::any_enabled() || wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Webhook Craft', 'webhook-craft' ),
				'description' => __( 'Discover, check and preview Webhook Craft flows. These tools never send a webhook, publish or enable a flow, or read credentials.', 'webhook-craft' ),
			)
		);
	}

	/**
	 * Registers the tools whose group is on.
	 */
	public function register_abilities(): void {
		// WordPress 6.9 added these functions; the plugin supports 6.6 (D82).
		if ( ! function_exists( 'wp_has_ability' ) || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		foreach ( self::abilities() as $ability ) {
			$name = AbilityRunner::full_name( $ability );
			if ( ! AgentSettings::enabled( $ability->group() ) || wp_has_ability( $name ) ) {
				continue;
			}

			$runner = $this->runner;
			wp_register_ability(
				$name,
				array(
					'label'               => $ability->label(),
					'description'         => $ability->description(),
					'category'            => self::CATEGORY,
					'input_schema'        => $ability->input_schema(),
					'output_schema'       => $ability->output_schema(),
					'execute_callback'    => static fn ( mixed $input = null ): mixed => $runner->execute( $ability, $input ),
					'permission_callback' => static fn (): bool => $runner->permission( $ability ),
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}
	}
}
