<?php
/**
 * Integration tests for the MCP switch of the agent tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use WP_REST_Request;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilitiesAdapter;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityRunner;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Checkpoint 6C (docs/PHASE_6_PLAN.md D79; ADR-0031): the fifth switch offers the tools of the
 * discovery, read and log groups that are on to MCP clients, through an explicit
 * `meta.mcp.public`. It turns no group on, and draft tools always state `false`. These tests
 * need no MCP Adapter; tests/Integration/Mcp runs the tools through it.
 */
#[Group( 'abilities' )]
final class AgentMcpSwitchTest extends IntegrationTestCase {

	use AbilityHarness;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		self::unregister();
		add_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		self::unregister();
		remove_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http_calls, 'No request is ever sent.' );
		parent::tearDown();
	}

	public function test_the_mcp_switch_alone_registers_nothing(): void {
		$this->register_groups( array( AgentSettings::MCP ), new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z' ) ), self::vault() );

		self::assertSame( array(), self::ours() );
		self::assertFalse( wp_has_ability_category( AbilitiesAdapter::CATEGORY ) );
	}

	public function test_mcp_is_offered_only_for_discovery_read_and_logs_and_only_while_the_switch_is_on(): void {
		$clock = new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z' ) );
		$vault = self::vault();

		foreach ( array( false, true ) as $mcp ) {
			$this->register_groups( $mcp ? array_merge( AgentSettings::GROUPS, array( AgentSettings::MCP ) ) : AgentSettings::GROUPS, $clock, $vault );
			self::assertCount( count( AbilitiesAdapter::abilities() ), self::ours(), 'Every tool is registered.' );

			foreach ( AbilitiesAdapter::abilities() as $ability ) {
				$name = AbilityRunner::full_name( $ability );
				$meta = wp_get_ability( $name )?->get_meta() ?? array();
				$want = $mcp && AgentSettings::DRAFTS !== $ability->group();
				self::assertSame( array( 'public' => $want ), $meta['mcp'] ?? null, $name . ( $mcp ? ' with' : ' without' ) . ' the MCP switch.' );
				self::assertNotTrue( $meta['public'] ?? null, $name . ': never public.' );
				self::assertTrue( $meta['show_in_rest'] ?? null, $name );
			}
		}
	}

	public function test_mcp_follows_each_group_switch(): void {
		$clock = new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z' ) );
		$vault = self::vault();

		foreach ( AgentSettings::GROUPS as $group ) {
			$this->register_groups( array( $group, AgentSettings::MCP ), $clock, $vault );
			foreach ( self::ours() as $name ) {
				$ability = wp_get_ability( $name );
				self::assertNotNull( $ability );
				self::assertSame( AgentSettings::DRAFTS !== $group, $ability->get_meta()['mcp']['public'] ?? null, $name );
			}
			self::assertNotSame( array(), self::ours(), $group );
		}
	}

	public function test_the_settings_route_saves_and_reports_the_mcp_switch_on_its_own(): void {
		$request = new WP_REST_Request( 'PATCH', '/webhook-craft/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'agent_access' => array( 'mcp' => true ) ) ) );
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		self::assertIsArray( $data );
		self::assertTrue( $data['agent_access']['mcp'] ?? null );
		foreach ( AgentSettings::GROUPS as $group ) {
			self::assertFalse( $data['agent_access'][ $group ] ?? null, $group . ' stays off.' );
		}
		self::assertSame( array( 'mcp' => '1' ), get_option( AgentSettings::OPTION ) );
		self::assertFalse( AgentSettings::any_enabled(), 'The MCP switch turns no tool group on.' );
		foreach ( AgentSettings::MCP_GROUPS as $group ) {
			self::assertFalse( AgentSettings::offered_to_mcp( $group ), $group );
		}
	}
}
