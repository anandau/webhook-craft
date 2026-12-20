<?php
/**
 * PHPUnit bootstrap for the WooCommerce integration suite (decisions D55 and D56, ADR-0025).
 *
 * It runs only on the disposable WooCommerce site of `.wp-env.woocommerce.json`, after the
 * general integration bootstrap has refused any other site. It also refuses to run unless
 * WooCommerce 9.0 or later is active and the order storage is the one this run must cover,
 * named by `WEBHOOK_CRAFT_EXPECT_HPOS` (`yes` or `no`), so a run in the wrong mode fails
 * instead of passing for the other one.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/bootstrap.php';

use Automattic\WooCommerce\Utilities\OrderUtil;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;

if ( null !== WooCommerceSupport::unavailable_reason() ) {
	fwrite( STDERR, "Refusing to run: WooCommerce 9.0 or later is not active on this site.\n" );
	exit( 1 );
}

$webhook_craft_expect_hpos = getenv( 'WEBHOOK_CRAFT_EXPECT_HPOS' );
if ( ! in_array( $webhook_craft_expect_hpos, array( 'yes', 'no' ), true ) ) {
	fwrite( STDERR, "Set WEBHOOK_CRAFT_EXPECT_HPOS to yes or no: the order storage this run covers.\n" );
	exit( 1 );
}

if ( OrderUtil::custom_orders_table_usage_is_enabled() !== ( 'yes' === $webhook_craft_expect_hpos ) ) {
	fwrite( STDERR, "Refusing to run: the order storage is not the one WEBHOOK_CRAFT_EXPECT_HPOS names.\n" );
	exit( 1 );
}
