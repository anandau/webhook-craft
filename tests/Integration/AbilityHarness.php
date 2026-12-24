<?php
/**
 * Shared steps of the agent tool tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AgentRecords;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilitiesAdapter;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityRunner;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Registers the plugin's tools the way a new request would, and runs them directly or through
 * the REST route. Any HTTP request fails the test.
 */
trait AbilityHarness {

	/**
	 * Requests WordPress HTTP was asked to make.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	/**
	 * Counts and refuses any HTTP request.
	 */
	public function no_http(): WP_Error {
		++$this->http_calls;

		return new WP_Error( 'webhook_craft_test_no_http', 'No HTTP in tests.' );
	}

	/**
	 * Switches the given groups on (and every other off), then registers the tools of a test
	 * adapter as a new request would: the core registries are rebuilt, so core fires its
	 * registration hooks again.
	 *
	 * @param string[]   $groups Groups switched on, and `mcp` for the MCP switch.
	 * @param FixedClock $clock  Clock of the quota and audit.
	 * @param Vault      $vault  Vault of the tools' services.
	 */
	private function register_groups( array $groups, FixedClock $clock, Vault $vault ): void {
		$changes = array();
		foreach ( AgentSettings::SWITCHES as $group ) {
			$changes[ $group ] = in_array( $group, $groups, true );
		}
		AgentSettings::save( $changes );

		$adapter  = new AbilitiesAdapter( new AbilityRunner( static fn () => Plugin::rest_services( $vault ), new AgentRecords( self::wpdb(), $clock ) ) );
		$category = array( $adapter, 'register_category' );
		$tools    = array( $adapter, 'register_abilities' );
		add_action( 'wp_abilities_api_categories_init', $category, 0, 0 );
		add_action( 'wp_abilities_api_init', $tools, 0, 0 );
		try {
			self::rebuild_registries();
		} finally {
			remove_action( 'wp_abilities_api_categories_init', $category, 0 );
			remove_action( 'wp_abilities_api_init', $tools, 0 );
		}
	}

	/**
	 * Drops the core ability and category registries and builds them again.
	 */
	private static function rebuild_registries(): void {
		foreach ( array( \WP_Abilities_Registry::class, \WP_Ability_Categories_Registry::class ) as $registry ) {
			( new \ReflectionProperty( $registry, 'instance' ) )->setValue( null, null );
		}
		wp_get_abilities();
	}

	/**
	 * Removes the plugin's tools and category, whoever registered them.
	 */
	private static function unregister(): void {
		delete_option( AgentSettings::OPTION );
		self::rebuild_registries();
	}

	/**
	 * Names of the registered `webhook-craft/` abilities, in registration order.
	 *
	 * @return list<string>
	 */
	private static function ours(): array {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), AbilitiesAdapter::NAMESPACE . '/' ) ) {
				$names[] = $ability->get_name();
			}
		}

		return $names;
	}

	/**
	 * Runs a tool directly.
	 *
	 * @param string               $tool  Tool name.
	 * @param array<string, mixed> $input Input.
	 * @return mixed
	 */
	private static function tool( string $tool, array $input = array() ): mixed {
		$ability = wp_get_ability( AbilitiesAdapter::NAMESPACE . '/' . $tool );
		self::assertNotNull( $ability, $tool );

		return $ability->execute( $input );
	}

	/**
	 * Runs a tool through the REST route: GET with the input in the query for a read-only
	 * tool, POST with a JSON body otherwise.
	 *
	 * @param string               $tool  Tool name.
	 * @param array<string, mixed> $input Input.
	 */
	private static function rest( string $tool, array $input = array() ): WP_REST_Response {
		$ability  = wp_get_ability( AbilitiesAdapter::NAMESPACE . '/' . $tool );
		$readonly = null !== $ability && true === ( $ability->get_meta()['annotations']['readonly'] ?? null );
		$request  = new WP_REST_Request( $readonly ? 'GET' : 'POST', '/wp-abilities/v1/abilities/' . AbilitiesAdapter::NAMESPACE . '/' . $tool . '/run' );
		if ( array() !== $input ) {
			if ( $readonly ) {
				$request->set_query_params( array( 'input' => $input ) );
			} else {
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body( (string) wp_json_encode( array( 'input' => $input ) ) );
			}
		}

		return rest_do_request( $request );
	}

	/**
	 * A REST response's error code.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private static function code( WP_REST_Response $response ): string {
		$data = $response->get_data();

		return is_array( $data ) && is_string( $data['code'] ?? null ) ? $data['code'] : '';
	}

	/**
	 * A new user with a role.
	 *
	 * @param string $role Role.
	 */
	private static function user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_agent_' . $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		self::assertIsInt( $id );

		return $id;
	}
}
