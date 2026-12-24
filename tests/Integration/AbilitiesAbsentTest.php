<?php
/**
 * The plugin on WordPress without the Abilities API.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AgentRecords;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilitiesAdapter;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityRunner;
use WPVibes\WebhookCraft\Rest\HealthController;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * 6A criterion 1 (docs/PHASE_6_PLAN.md; ADR-0029) on WordPress 6.6 to 6.8: with the switch on
 * or off, the adapter hooks nothing, the settings and health say the tools are unavailable,
 * and the rest of the plugin works. The CI job on WordPress 6.6 runs this group; the jobs on
 * 6.9 and the latest run the `abilities` group instead.
 */
#[Group( 'abilities-absent' )]
final class AbilitiesAbsentTest extends IntegrationTestCase {

	protected function tearDown(): void {
		delete_option( AgentSettings::OPTION );
		parent::tearDown();
	}

	public function test_nothing_is_hooked_and_the_plugin_works_without_the_api(): void {
		self::assertFalse( function_exists( 'wp_register_ability' ), 'This job runs on WordPress before 6.9.' );
		self::assertFalse( AgentSettings::api_available() );

		AgentSettings::save( array( AgentSettings::DISCOVERY => true ) );
		self::assertTrue( AgentSettings::enabled( AgentSettings::DISCOVERY ), 'The switch is kept for when WordPress is updated.' );

		$adapter = new AbilitiesAdapter( new AbilityRunner( static fn () => Plugin::rest_services( self::vault() ), new AgentRecords( self::wpdb(), new FixedClock() ) ) );
		$adapter->hook();
		self::assertFalse( has_action( 'wp_abilities_api_init', array( $adapter, 'register_abilities' ) ) );
		self::assertFalse( has_action( 'wp_abilities_api_categories_init', array( $adapter, 'register_category' ) ) );

		self::assertSame(
			array(
				'agent_access' => array(
					'available' => false,
					'discovery' => true,
					'read'      => false,
					'drafts'    => false,
					'logs'      => false,
					'mcp'       => false,
				),
			),
			AgentSettings::state()
		);

		$health = ( new HealthController( Plugin::rest_services( self::vault() ), new FixedClock() ) )->report();
		self::assertFalse( $health['agents']['available'] );
		self::assertSame(
			array(
				'calls'   => 0,
				'refused' => 0,
			),
			$health['agents']['last_day']
		);

		self::assertNotSame( array(), Plugin::rest_services( self::vault() )->catalog->to_array()['triggers'], 'The catalog still answers.' );
	}
}
