<?php
/**
 * Activation probe for the release job (checkpoint 5D).
 *
 * Loaded with `wp --require=…/activation-probe.php plugin activate webhook-craft`, before
 * WordPress, on the disposable release site only. It changes nothing: it writes to stderr
 * each step of that one activation and, at shutdown, the last PHP error, the output still
 * buffered and whether the plugin ended active. This shows where an activation that prints
 * nothing stops.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

/**
 * Writes one probe line to stderr.
 *
 * @param string $line Line.
 */
function webhook_craft_probe( string $line ): void {
	fwrite( STDERR, 'probe: ' . $line . "\n" );
}

$webhook_craft_probe_plugin = 'webhook-craft/webhook-craft.php';

WP_CLI::add_wp_hook(
	'activate_plugin',
	static function ( string $plugin ): void {
		webhook_craft_probe( 'activate_plugin ' . $plugin );
	},
	PHP_INT_MIN
);
WP_CLI::add_wp_hook(
	'activate_' . $webhook_craft_probe_plugin,
	static function (): void {
		webhook_craft_probe( 'activation hook: start' );
	},
	PHP_INT_MIN
);
WP_CLI::add_wp_hook(
	'activate_' . $webhook_craft_probe_plugin,
	static function (): void {
		webhook_craft_probe( 'activation hook: end' );
	},
	PHP_INT_MAX
);
WP_CLI::add_wp_hook(
	'update_option_active_plugins',
	static function (): void {
		webhook_craft_probe( 'active_plugins saved' );
	},
	PHP_INT_MAX
);
WP_CLI::add_wp_hook(
	'activated_plugin',
	static function ( string $plugin ): void {
		webhook_craft_probe( 'activated_plugin ' . $plugin );
	},
	PHP_INT_MAX
);

register_shutdown_function(
	static function () use ( $webhook_craft_probe_plugin ): void {
		webhook_craft_probe( 'shutdown; last error: ' . (string) json_encode( error_get_last() ) );
		while ( ob_get_level() > 0 ) {
			$webhook_craft_buffer = ob_get_clean();
			webhook_craft_probe( 'buffered output: ' . substr( is_string( $webhook_craft_buffer ) ? $webhook_craft_buffer : '', 0, 4000 ) );
		}
		if ( ! function_exists( 'get_option' ) ) {
			webhook_craft_probe( 'WordPress did not load' );
			return;
		}
		$webhook_craft_active = (array) get_option( 'active_plugins', array() );
		webhook_craft_probe( 'active at shutdown: ' . ( in_array( $webhook_craft_probe_plugin, $webhook_craft_active, true ) ? 'yes' : 'no' ) );
	}
);
