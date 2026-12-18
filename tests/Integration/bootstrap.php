<?php
/**
 * PHPUnit bootstrap for the WordPress integration suite (decisions D14 and D17).
 *
 * The suite creates, truncates and drops the plugin's tables, so it runs only on a disposable
 * site: the separate wp-env environment of `.wp-env.integration.json`, whose own containers
 * and database hold nothing else. That site defines `WEBHOOK_CRAFT_INTEGRATION_SITE` as true
 * and is a `local` environment. Any other site, including the normal development
 * environment, is refused before a single test runs.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

$webhook_craft_wp_load = getenv( 'WEBHOOK_CRAFT_WP_LOAD' );
$webhook_craft_wp_load = is_string( $webhook_craft_wp_load ) && '' !== $webhook_craft_wp_load ? $webhook_craft_wp_load : '/var/www/html/wp-load.php';

if ( ! is_readable( $webhook_craft_wp_load ) ) {
	fwrite( STDERR, "WordPress not found. Run the integration suite in the integration wp-env environment (see docs/DEVELOPMENT.md).\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';

require $webhook_craft_wp_load;
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! defined( 'WEBHOOK_CRAFT_INTEGRATION_SITE' ) || true !== constant( 'WEBHOOK_CRAFT_INTEGRATION_SITE' ) || 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Refusing to run: this is not the disposable integration site (WEBHOOK_CRAFT_INTEGRATION_SITE). The suite would erase plugin data.\n" );
	exit( 1 );
}
