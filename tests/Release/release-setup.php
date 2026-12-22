<?php
/**
 * Release smoke test, step 1 (see release-support.php): checks the installed files, the
 * master key and the WooCommerce triggers, then publishes and enables a flow made from the
 * post-published fixture.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;

require __DIR__ . '/release-support.php';

// The plugin runs from the zip's files alone.
$webhook_craft_dir = WP_PLUGIN_DIR . '/webhook-craft';
webhook_craft_smoke_check( dirname( WEBHOOK_CRAFT_FILE ) === $webhook_craft_dir, 'the plugin is not loaded from wp-content/plugins/webhook-craft' );
foreach ( array( 'composer.json', 'package.json', 'node_modules', 'tests', 'admin', 'tools', 'docs' ) as $webhook_craft_path ) {
	webhook_craft_smoke_check( ! file_exists( $webhook_craft_dir . '/' . $webhook_craft_path ), 'the installed plugin holds ' . $webhook_craft_path );
}
foreach ( array( 'LICENSE', 'readme.txt', 'vendor/autoload.php', 'vendor-prefixed/autoload.php', 'assets/build/index.js', 'assets/build/index.asset.php' ) as $webhook_craft_path ) {
	webhook_craft_smoke_check( is_file( $webhook_craft_dir . '/' . $webhook_craft_path ), 'the installed plugin lacks ' . $webhook_craft_path );
}
webhook_craft_smoke_check( 'ready' === MasterKeyring::from_environment()->status(), 'the master key is not ready' );

// The WooCommerce triggers load exactly when WooCommerce is active.
$webhook_craft_unavailable = WooCommerceSupport::unavailable_triggers();
if ( class_exists( 'WooCommerce' ) ) {
	webhook_craft_smoke_check( array() === $webhook_craft_unavailable, 'WooCommerce is active, yet its triggers are unavailable' );
} else {
	webhook_craft_smoke_check( isset( $webhook_craft_unavailable['wc.order.paid'] ), 'WooCommerce is absent, yet its triggers are offered' );
}

wp_set_current_user( 1 );
$webhook_craft_services = Plugin::rest_services();
$webhook_craft_fixture  = file_get_contents( dirname( __DIR__ ) . '/Fixtures/flows/post-published.v1.json' );
webhook_craft_smoke_check( is_string( $webhook_craft_fixture ), 'the fixture is unreadable' );
$webhook_craft_flow = $webhook_craft_services->flows->create( 'Release smoke flow', 1 );
$webhook_craft_services->lifecycle->publish( $webhook_craft_flow->id, (string) $webhook_craft_fixture, $webhook_craft_flow->lock_version, 1 );
$webhook_craft_flow = $webhook_craft_services->flows->find( $webhook_craft_flow->id );
if ( null === $webhook_craft_flow ) {
	webhook_craft_smoke_fail( 'the flow was not saved' );
}
$webhook_craft_services->lifecycle->enable( $webhook_craft_flow->id, $webhook_craft_flow->lock_version, 1 );

echo "WEBHOOK_CRAFT_SMOKE=setup ok\n";
