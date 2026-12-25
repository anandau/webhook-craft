<?php
/**
 * Plugin Name: Webhook Craft browser-test AI provider
 * Description: An in-memory AI provider for the disposable browser-test site only (Phase 7B). It
 * answers from memory and never makes a request.
 *
 * Loaded as a must-use plugin on the site of .wp-env.e2e.json only. It does nothing elsewhere,
 * or before WordPress 7.0, which brings the AI Client.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WordPress\AiClient\AiClient;
use WPVibes\WebhookCraft\Tests\Support\Ai\FakeAiModel;
use WPVibes\WebhookCraft\Tests\Support\Ai\FakeAiProvider;

if ( ! defined( 'WEBHOOK_CRAFT_E2E_SITE' ) || true !== constant( 'WEBHOOK_CRAFT_E2E_SITE' ) || 'local' !== wp_get_environment_type() ) {
	return;
}

add_action(
	'init',
	static function (): void {
		if ( ! class_exists( AiClient::class ) || ! function_exists( 'wp_ai_client_prompt' ) ) {
			return;
		}

		$support = WP_PLUGIN_DIR . '/webhook-craft/tests/Support/Ai/';
		foreach ( array( 'FakeAiAvailability', 'FakeAiDirectory', 'FakeAiModel', 'FakeAiProvider' ) as $webhook_craft_class ) {
			require_once $support . $webhook_craft_class . '.php';
		}

		$registry = AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( FakeAiProvider::ID ) ) {
			// Before the connectors are set up (init, priority 15), so core lists it as a connector.
			$registry->registerProvider( FakeAiProvider::class );
		}
	},
	5
);

/*
 * The model's answer for each proposal request, chosen from the request: "[fail]" in the text
 * gives an answer that cannot be used; a field chain gets two steps; anything else gets a flow
 * for published posts, with a destination the plugin must leave out.
 */
add_filter(
	'rest_pre_dispatch',
	static function ( $result, $server, $request ) {
		if ( ! $request instanceof WP_REST_Request || '/webhook-craft/v1/ai/proposals' !== $request->get_route() || ! class_exists( FakeAiModel::class ) ) {
			return $result;
		}

		$text   = (string) $request->get_param( 'text' );
		$target = (string) $request->get_param( 'target' );
		if ( str_contains( $text, '[fail]' ) ) {
			FakeAiModel::reset( 'This is not the requested format.' );
			return $result;
		}

		$candidate = 'field_chain' === $target
			? array(
				array(
					'id'      => 'text.trim',
					'options' => (object) array(),
				),
				array(
					'id'      => 'text.upper',
					'options' => (object) array(),
				),
			)
			: array(
				'schema_version' => 1,
				'trigger'        => array(
					'id'      => 'wp.post.published',
					'options' => (object) array(),
				),
				'conditions'     => null,
				'payload'        => array(
					'kind'    => 'object',
					'entries' => array(
						array(
							'key'   => 'title',
							'value' => array(
								'kind' => 'field',
								'ref'  => 'post.title',
							),
						),
						array(
							'key'   => 'id',
							'value' => array(
								'kind' => 'field',
								'ref'  => 'post.id',
							),
						),
					),
				),
				'destination'    => array( 'url' => 'https://crm.example.com/hook' ),
				'delivery'       => array(
					'max_attempts'         => 5,
					'retry_mode'           => 'safe_only',
					'missing_value_policy' => 'error',
				),
			);

		FakeAiModel::reset(
			(string) wp_json_encode(
				array(
					'candidate_json' => (string) wp_json_encode( $candidate, JSON_UNESCAPED_SLASHES ),
					'assumptions'    => array( 'Published posts only.' ),
					'unresolved'     => array(),
				),
				JSON_UNESCAPED_SLASHES
			)
		);

		return $result;
	},
	10,
	3
);
