<?php
/**
 * Reports the checkout test site's WooCommerce version, orders and deliveries to the browser
 * tests, read only: each order's ID, number, status and how it was created, and each delivery's
 * state with its frozen body. The bodies hold the synthetic checkout details the tests typed, nothing else.
 *
 * Load with `wp eval "require …"` on the site of .wp-env.e2e-woocommerce.json only.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;

if ( ! defined( 'WEBHOOK_CRAFT_E2E_CHECKOUT_SITE' ) || true !== constant( 'WEBHOOK_CRAFT_E2E_CHECKOUT_SITE' ) || 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Refusing to inspect: this is not the disposable checkout test site (WEBHOOK_CRAFT_E2E_CHECKOUT_SITE).\n" );
	exit( 1 );
}

global $wpdb;

$webhook_craft_report = array(
	'woocommerce' => WC_VERSION,
	'orders'      => array(),
	'deliveries'  => array(),
);

$webhook_craft_orders = wc_get_orders(
	array(
		'limit'   => -1,
		'type'    => 'shop_order',
		'status'  => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
		'orderby' => 'ID',
		'order'   => 'ASC',
	)
);
foreach ( is_array( $webhook_craft_orders ) ? $webhook_craft_orders : array() as $webhook_craft_order ) {
	if ( $webhook_craft_order instanceof WC_Order ) {
		$webhook_craft_report['orders'][] = array(
			'id'          => $webhook_craft_order->get_id(),
			'number'      => (string) $webhook_craft_order->get_order_number(),
			'status'      => $webhook_craft_order->get_status(),
			'created_via' => $webhook_craft_order->get_created_via(),
		);
	}
}

$webhook_craft_deliveries = Plugin::rest_services()->deliveries;
$webhook_craft_ids        = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id', $wpdb->prefix . Schema::DELIVERIES ) );
foreach ( $webhook_craft_ids as $webhook_craft_id ) {
	$webhook_craft_delivery = $webhook_craft_deliveries->find( (int) $webhook_craft_id );
	if ( null === $webhook_craft_delivery ) {
		continue;
	}
	$webhook_craft_body = null;
	if ( $webhook_craft_delivery->has_request ) {
		$webhook_craft_request = json_decode( $webhook_craft_deliveries->request( $webhook_craft_delivery ), true );
		if ( is_array( $webhook_craft_request ) && is_string( $webhook_craft_request['body_base64'] ?? null ) ) {
			$webhook_craft_body = json_decode( sodium_base642bin( $webhook_craft_request['body_base64'], SODIUM_BASE64_VARIANT_ORIGINAL ), true );
		}
	}
	$webhook_craft_report['deliveries'][] = array(
		'id'            => $webhook_craft_delivery->id,
		'flow_id'       => $webhook_craft_delivery->flow_id,
		'trigger_id'    => $webhook_craft_delivery->trigger_id,
		'source_type'   => $webhook_craft_delivery->source_type,
		'source_id'     => $webhook_craft_delivery->source_id,
		'status'        => $webhook_craft_delivery->status,
		'attempt_count' => $webhook_craft_delivery->attempt_count,
		'is_test'       => $webhook_craft_delivery->is_test,
		'body'          => $webhook_craft_body,
	);
}

// One line the browser tests read; nothing else is printed.
echo 'WEBHOOK_CRAFT_INSPECT=' . wp_json_encode( $webhook_craft_report ) . "\n";
