<?php
/**
 * Seeds the disposable checkout test site (decisions D50 and D56): WooCommerce set up for guest
 * cash-on-delivery orders in INR, the two products of the §16 A order, a classic checkout page
 * next to WooCommerce's block checkout page, and an enabled flow made from the pilot fixture.
 * Nothing is sent: the site is not a production site, so the send gate holds every delivery,
 * and WordPress blocks outbound HTTP.
 *
 * Load with `wp eval "require …"` on the site of .wp-env.e2e-woocommerce.json only. It erases
 * the plugin's flows and deliveries, every order and every product first, so it refuses any
 * other site.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;

if ( ! defined( 'WEBHOOK_CRAFT_E2E_CHECKOUT_SITE' ) || true !== constant( 'WEBHOOK_CRAFT_E2E_CHECKOUT_SITE' ) || 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Refusing to seed: this is not the disposable checkout test site (WEBHOOK_CRAFT_E2E_CHECKOUT_SITE).\n" );
	exit( 1 );
}
if ( ! function_exists( 'WC' ) || ! class_exists( WC_Install::class ) ) {
	fwrite( STDERR, "Seed failed: WooCommerce is not active.\n" );
	exit( 1 );
}

/**
 * Stops the seed with a message, so the tests never run against a half-seeded site.
 *
 * @param string $what What failed.
 */
function webhook_craft_e2e_fail( string $what ): never {
	fwrite( STDERR, "Seed failed: {$what}.\n" );
	exit( 1 );
}

global $wpdb;

foreach ( array( Schema::ATTEMPTS, Schema::DELIVERIES, Schema::REVISIONS, Schema::FLOWS, Schema::CREDENTIALS ) as $webhook_craft_table ) {
	if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . $webhook_craft_table ) ) ) {
		webhook_craft_e2e_fail( 'emptying ' . $webhook_craft_table );
	}
}

// Orders of earlier runs, drafts included, and products, so each run starts from the same store.
$webhook_craft_orders = wc_get_orders(
	array(
		'limit'  => -1,
		'type'   => 'shop_order',
		'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
	)
);
foreach ( is_array( $webhook_craft_orders ) ? $webhook_craft_orders : array() as $webhook_craft_order ) {
	if ( $webhook_craft_order instanceof WC_Order ) {
		$webhook_craft_order->delete( true );
	}
}
$webhook_craft_products = wc_get_products(
	array(
		'limit'  => -1,
		'status' => array( 'publish', 'draft', 'private', 'trash' ),
	)
);
foreach ( is_array( $webhook_craft_products ) ? $webhook_craft_products : array() as $webhook_craft_product ) {
	if ( $webhook_craft_product instanceof WC_Product ) {
		$webhook_craft_product->delete( true );
	}
}

// A store in India selling in rupees to guests, with cash on delivery as its only payment method.
update_option( 'timezone_string', 'Asia/Kolkata' );
update_option( 'woocommerce_default_country', 'IN:RJ' );
update_option( 'woocommerce_currency', 'INR' );
update_option( 'woocommerce_price_num_decimals', '2' );
update_option( 'woocommerce_calc_taxes', 'no' );
update_option( 'woocommerce_enable_guest_checkout', 'yes' );
update_option( 'woocommerce_enable_checkout_login_reminder', 'no' );
update_option( 'woocommerce_default_customer_address', 'base' );
// Newer WooCommerce starts new stores in coming-soon mode, which hides the shop from guests.
update_option( 'woocommerce_coming_soon', 'no' );
$webhook_craft_cod = get_option( 'woocommerce_cod_settings', array() );
update_option(
	'woocommerce_cod_settings',
	array_merge(
		is_array( $webhook_craft_cod ) ? $webhook_craft_cod : array(),
		array(
			'enabled'            => 'yes',
			'title'              => 'Cash on delivery',
			'enable_for_virtual' => 'yes',
			'enable_for_methods' => array(),
		)
	)
);

/**
 * A published virtual product, so checkout needs no shipping method.
 *
 * @param string $name  Name.
 * @param string $price Regular price.
 * @param string $sku   SKU, or empty for none.
 */
function webhook_craft_e2e_product( string $name, string $price, string $sku ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( $price );
	$product->set_virtual( true );
	$product->set_status( 'publish' );
	if ( '' !== $sku ) {
		$product->set_sku( $sku );
	}
	$id = $product->save();
	if ( $id <= 0 ) {
		webhook_craft_e2e_fail( 'the product ' . $name );
	}

	return $id;
}

$webhook_craft_products = array(
	'ker_sangri' => webhook_craft_e2e_product( 'Ker Sangri Pickle', '299', 'KSP-250' ),
	'lahsun'     => webhook_craft_e2e_product( 'Lahsun Chutney', '251', '' ),
);

// WooCommerce's own checkout page holds the checkout block; a second page holds the classic
// shortcode checkout.
$webhook_craft_block_id = wc_get_page_id( 'checkout' );
if ( $webhook_craft_block_id <= 0 || 'publish' !== get_post_status( $webhook_craft_block_id ) ) {
	WC_Install::create_pages();
	$webhook_craft_block_id = wc_get_page_id( 'checkout' );
}
$webhook_craft_block_page = get_post( $webhook_craft_block_id );
if ( ! $webhook_craft_block_page instanceof WP_Post || ! has_block( 'woocommerce/checkout', $webhook_craft_block_page ) ) {
	webhook_craft_e2e_fail( 'the checkout page does not hold the checkout block' );
}

$webhook_craft_classic    = get_page_by_path( 'classic-checkout' );
$webhook_craft_classic_id = $webhook_craft_classic instanceof WP_Post ? $webhook_craft_classic->ID : wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Classic checkout',
		'post_name'    => 'classic-checkout',
		'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
	),
	true
);
if ( is_wp_error( $webhook_craft_classic_id ) || $webhook_craft_classic_id <= 0 ) {
	webhook_craft_e2e_fail( 'the classic checkout page' );
}

// The pilot flow of ARCHITECTURE.md §16 A, published and enabled, so checkouts queue it.
wp_set_current_user( 1 );
$webhook_craft_services = Plugin::rest_services();
$webhook_craft_flow     = $webhook_craft_services->flows->create( 'Pilot order flow', 1 );
$webhook_craft_contents = file_get_contents( dirname( __DIR__, 2 ) . '/Fixtures/flows/order-pilot.v1.json' );
if ( false === $webhook_craft_contents ) {
	webhook_craft_e2e_fail( 'the pilot fixture is unreadable' );
}
$webhook_craft_services->lifecycle->publish( $webhook_craft_flow->id, $webhook_craft_contents, $webhook_craft_flow->lock_version, 1 );
$webhook_craft_flow_id = $webhook_craft_flow->id;
$webhook_craft_flow    = $webhook_craft_services->flows->find( $webhook_craft_flow_id );
if ( null === $webhook_craft_flow ) {
	webhook_craft_e2e_fail( 'the flow was not saved' );
}
$webhook_craft_services->lifecycle->enable( $webhook_craft_flow_id, $webhook_craft_flow->lock_version, 1 );

// One line the browser tests read; nothing else is printed.
echo 'WEBHOOK_CRAFT_SEED=' . wp_json_encode(
	array(
		'flow'     => $webhook_craft_flow_id,
		'products' => $webhook_craft_products,
		'classic'  => wp_make_link_relative( (string) get_permalink( $webhook_craft_classic_id ) ),
		'block'    => wp_make_link_relative( (string) get_permalink( $webhook_craft_block_id ) ),
	)
) . "\n";
