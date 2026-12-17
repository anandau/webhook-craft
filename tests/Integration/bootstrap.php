<?php
/**
 * PHPUnit bootstrap for the WordPress integration suite (decision D14).
 *
 * Loads WordPress from the wp-env `cli` container (or `WEBHOOK_CRAFT_WP_LOAD`) with its real
 * database. It refuses to run unless the site is a `local` or `development` environment, so
 * it can never touch a production database.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

$webhook_craft_wp_load = getenv( 'WEBHOOK_CRAFT_WP_LOAD' );
$webhook_craft_wp_load = is_string( $webhook_craft_wp_load ) && '' !== $webhook_craft_wp_load ? $webhook_craft_wp_load : '/var/www/html/wp-load.php';

if ( ! is_readable( $webhook_craft_wp_load ) ) {
	fwrite( STDERR, "WordPress not found. Run the integration suite inside wp-env (composer test:integration).\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';

require $webhook_craft_wp_load;
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	fwrite( STDERR, "Refusing to run integration tests outside a local or development environment.\n" );
	exit( 1 );
}
