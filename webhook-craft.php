<?php
/**
 * Plugin Name:       Webhook Craft
 * Description:       WordPress-native outbound webhook builder and data transformation engine.
 * Version:           0.1.0-alpha.1
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * WC requires at least: 9.0
 * Author:            WPVibes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       webhook-craft
 * Domain Path:       /languages
 *
 * @package WPVibes\WebhookCraft
 */

// This file must stay parseable by old PHP versions so the version guard below can run.
// Keep modern syntax in src/ only.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WEBHOOK_CRAFT_VERSION', '0.1.0-alpha.1' );
define( 'WEBHOOK_CRAFT_FILE', __FILE__ );
define( 'WEBHOOK_CRAFT_MIN_PHP', '8.1' );
define( 'WEBHOOK_CRAFT_MIN_WP', '6.6' );

/**
 * Whether the runtime meets the plugin's provisional platform floors (ADR-0001).
 *
 * @return bool
 */
function webhook_craft_requirements_met() {
	global $wp_version;

	return version_compare( PHP_VERSION, WEBHOOK_CRAFT_MIN_PHP, '>=' )
		&& version_compare( (string) $wp_version, WEBHOOK_CRAFT_MIN_WP, '>=' )
		&& is_readable( __DIR__ . '/vendor/autoload.php' )
		&& is_readable( __DIR__ . '/vendor-prefixed/autoload.php' )
		&& is_readable( __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php' );
}

/**
 * Shows an admin notice explaining why the plugin is not running.
 *
 * @return void
 */
function webhook_craft_requirements_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) || ! is_readable( __DIR__ . '/vendor-prefixed/autoload.php' ) || ! is_readable( __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
		$message = __( 'Webhook Craft is not running: its Composer packages are missing. Install a release build or run "composer install".', 'webhook-craft' );
	} else {
		$message = sprintf(
			/* translators: 1: required PHP version, 2: required WordPress version. */
			__( 'Webhook Craft is not running: it requires PHP %1$s and WordPress %2$s or newer.', 'webhook-craft' ),
			WEBHOOK_CRAFT_MIN_PHP,
			WEBHOOK_CRAFT_MIN_WP
		);
	}

	printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
}

/**
 * Activation hook. Refuses activation on unsupported platforms instead of fataling.
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 * @return void
 */
function webhook_craft_activate( $network_wide = false ) {
	if ( ! webhook_craft_requirements_met() ) {
		wp_die(
			esc_html__( 'Webhook Craft requires PHP 8.1, WordPress 6.6 and its bundled Composer autoloader.', 'webhook-craft' ),
			esc_html__( 'Plugin activation failed', 'webhook-craft' ),
			array( 'back_link' => true )
		);
	}

	require_once __DIR__ . '/vendor/autoload.php';
	require_once __DIR__ . '/vendor-prefixed/autoload.php';
	\WPVibes\WebhookCraft\Bootstrap\Lifecycle::activate( (bool) $network_wide );
}

/**
 * Deactivation hook.
 *
 * @return void
 */
function webhook_craft_deactivate() {
	if ( ! webhook_craft_requirements_met() ) {
		return;
	}

	require_once __DIR__ . '/vendor/autoload.php';
	require_once __DIR__ . '/vendor-prefixed/autoload.php';
	\WPVibes\WebhookCraft\Bootstrap\Lifecycle::deactivate();
}

register_activation_hook( __FILE__, 'webhook_craft_activate' );
register_deactivation_hook( __FILE__, 'webhook_craft_deactivate' );

if ( ! webhook_craft_requirements_met() ) {
	add_action( 'admin_notices', 'webhook_craft_requirements_notice' );
	return;
}

require_once __DIR__ . '/vendor/autoload.php';
// Runtime libraries bundled under the plugin's namespace prefix (D54).
require_once __DIR__ . '/vendor-prefixed/autoload.php';

// The bundled Action Scheduler (decisions D12 and D24) registers its version now; on
// plugins_loaded the newest copy among all plugins, WooCommerce's included, initialises.
require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';

add_action(
	'plugins_loaded',
	static function () {
		\WPVibes\WebhookCraft\Bootstrap\Plugin::boot( WEBHOOK_CRAFT_FILE, WEBHOOK_CRAFT_VERSION );
	}
);
