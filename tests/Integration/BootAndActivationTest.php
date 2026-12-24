<?php
/**
 * Booting twice and network activation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Bootstrap\Lifecycle;
use WPVibes\WebhookCraft\Bootstrap\Plugin;

/**
 * ARCHITECTURE.md §17.2: registration happens once, and network activation is refused.
 */
final class BootAndActivationTest extends IntegrationTestCase {

	protected function tearDown(): void {
		remove_all_filters( 'wp_die_handler' );

		parent::tearDown();
	}

	/**
	 * Every callback hooked on the site, by hook name.
	 *
	 * @return array<string, int>
	 */
	private static function hooked(): array {
		$counts = array();
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			$counts[ (string) $name ] = 0;
			foreach ( $hook->callbacks as $callbacks ) {
				$counts[ (string) $name ] += count( $callbacks );
			}
		}
		ksort( $counts );

		return $counts;
	}

	public function test_booting_again_registers_nothing_more(): void {
		self::assertGreaterThan( 0, did_action( 'plugins_loaded' ), 'The plugin booted with the site.' );
		$routes = count( rest_get_server()->get_routes( 'webhook-craft/v1' ) );
		self::assertGreaterThan( 0, $routes );
		$before = self::hooked();

		Plugin::boot( WEBHOOK_CRAFT_FILE, WEBHOOK_CRAFT_VERSION );
		Plugin::boot( WEBHOOK_CRAFT_FILE, WEBHOOK_CRAFT_VERSION );

		self::assertSame( $before, self::hooked(), 'No hook gained a callback.' );
		self::assertSame( $routes, count( rest_get_server()->get_routes( 'webhook-craft/v1' ) ) );
	}

	public function test_network_activation_is_refused_only_on_a_multisite_network(): void {
		add_filter(
			'wp_die_handler',
			static fn (): \Closure => static function ( string $message ): void {
				throw new \RuntimeException( esc_html( $message ) );
			}
		);

		Lifecycle::refuse_network_activation( false, false );
		Lifecycle::refuse_network_activation( true, false );
		Lifecycle::refuse_network_activation( false, true );

		try {
			Lifecycle::refuse_network_activation( true, true );
			self::fail( 'A network activation is refused.' );
		} catch ( \RuntimeException $stopped ) {
			self::assertStringContainsString( 'does not support network activation', $stopped->getMessage() );
		}
	}
}
