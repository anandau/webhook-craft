<?php
/**
 * Order provider against WooCommerce.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration\WooCommerce;

use WC_Coupon;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Providers\OrderProvider;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderSubmitted;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * ARCHITECTURE.md §6.2 and 4B criterion 2: fields through CRUD, the same in both storage modes.
 */
final class OrderProviderTest extends WooCommerceTestCase {

	/**
	 * Resolves fields of an order's submitted event.
	 *
	 * @param WC_Order $order Order.
	 * @return callable(string): DataValue
	 */
	private static function resolver( WC_Order $order ): callable {
		$event = ( new OrderSubmitted( new FixedClock() ) )->event( $order );
		self::assertNotNull( $event );
		$provider = new OrderProvider();
		$context  = new ResolutionContext( $event );

		return static fn ( string $field ): DataValue => $provider->resolve( $field, $context );
	}

	/**
	 * A text value.
	 *
	 * @param DataValue $value Value.
	 */
	private static function text( DataValue $value ): string {
		$raw = $value->raw();
		self::assertIsString( $raw );

		return $raw;
	}

	/**
	 * A value as plain JSON data.
	 *
	 * @param DataValue $value Value.
	 */
	private static function plain( DataValue $value ): mixed {
		return json_decode( JsonSerializer::for_payloads()->serialize( $value ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * The line items as plain JSON arrays.
	 *
	 * @param DataValue $value The `order.items` value.
	 * @return list<array<string, mixed>>
	 */
	private static function items( DataValue $value ): array {
		$items = self::plain( $value );
		self::assertIsArray( $items );
		self::assertTrue( array_is_list( $items ) );
		$lines = array();
		foreach ( $items as $item ) {
			self::assertIsArray( $item );
			$lines[] = $item;
		}

		return $lines;
	}

	public function test_the_pilot_order_reads_typed_stored_values(): void {
		$order = self::pilot_order();
		$field = self::resolver( $order );

		self::assertSame( $order->get_id(), $field( 'order.id' )->raw() );
		self::assertSame( array( ValueType::STRING, (string) $order->get_order_number() ), array( $field( 'order.number' )->type(), $field( 'order.number' )->raw() ), 'The number is text.' );
		self::assertSame( 'processing', $field( 'order.status' )->raw() );
		self::assertSame( 'INR', $field( 'order.currency' )->raw() );
		$amounts = array(
			'order.total'          => '849.00',
			'order.subtotal'       => '849.00',
			'order.discount_total' => '0.00',
			'order.shipping_total' => '0.00',
			'order.tax_total'      => '0.00',
		);
		foreach ( $amounts as $id => $amount ) {
			self::assertSame( array( ValueType::DECIMAL, $amount ), array( $field( $id )->type(), $field( $id )->raw() ), $id );
		}
		self::assertSame( 'cod', $field( 'order.payment_method' )->raw() );
		self::assertSame( 'Cash on delivery', $field( 'order.payment_method_title' )->raw() );
		self::assertSame( 0, $field( 'order.customer_id' )->raw(), 'A guest is customer 0; no user is inferred.' );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', self::text( $field( 'order.created_at' ) ) );
		self::assertSame( array(), $field( 'order.coupons' )->raw() );

		self::assertSame( 'ramesh sharma', $field( 'order.billing.full_name' )->raw() );
		self::assertSame( '9876543210', $field( 'order.billing.phone' )->raw() );
		self::assertSame( '+919876543210', $field( 'order.billing.phone_e164' )->raw(), 'Read with the billing country, IN.' );
		self::assertSame( '', $field( 'order.billing.address_1' )->raw(), 'An empty billing part is empty text.' );
		self::assertSame( ValueType::NULL, $field( 'order.shipping.phone' )->type(), 'No shipping address: null.' );
		self::assertSame( ValueType::NULL, $field( 'order.shipping.full_name' )->type() );
		self::assertTrue( $field( 'order.billing.password' )->is_missing() );
		self::assertTrue( $field( 'order.meta' )->is_missing() );

		$items = self::items( $field( 'order.items' ) );
		self::assertCount( 2, $items );
		self::assertSame( array( 'Ker Sangri Pickle', 2, '598.00', '598.00', '0.00', 0 ), array( $items[0]['name'], $items[0]['quantity'], $items[0]['subtotal'], $items[0]['total'], $items[0]['tax'], $items[0]['variation_id'] ) );
		self::assertStringStartsWith( 'KSP-250-', (string) $items[0]['sku'] );
		self::assertSame( array( 'Lahsun Chutney', 1, null ), array( $items[1]['name'], $items[1]['quantity'], $items[1]['sku'] ), 'A product without SKU: null.' );
	}

	public function test_a_variable_products_line_names_its_variation_and_keeps_its_own_sku_and_price(): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'Small', 'Medium' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'Cotton Tee' );
		$parent->set_sku( 'TEE-' . wp_generate_password( 6, false ) );
		$parent->set_attributes( array( $attribute ) );
		$parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'size' => 'Medium' ) );
		$variation->set_regular_price( '450.50' );
		$variation->set_sku( 'TEE-M-' . wp_generate_password( 6, false ) );
		$variation->save();

		$order = new WC_Order();
		$order->add_product( $variation, 3 );
		$order->set_currency( 'INR' );
		$order->calculate_totals( false );
		$order->set_status( 'processing' );
		$order->save();

		$items = self::items( self::resolver( $order )( 'order.items' ) );
		self::assertCount( 1, $items );
		self::assertSame( $parent->get_id(), $items[0]['product_id'], 'The product is the variable parent.' );
		self::assertSame( $variation->get_id(), $items[0]['variation_id'], 'The variation is named by its own ID.' );
		self::assertSame( $variation->get_sku(), $items[0]['sku'], "The variation's own SKU, not the parent's." );
		self::assertStringStartsWith( 'Cotton Tee', (string) $items[0]['name'] );
		self::assertSame( array( 3, '1351.50', '1351.50', '0.00' ), array( $items[0]['quantity'], $items[0]['subtotal'], $items[0]['total'], $items[0]['tax'] ), 'Exact decimal money for the variation price.' );
	}

	public function test_line_items_keep_the_stored_facts_after_product_changes(): void {
		$order    = self::pilot_order();
		$products = array();
		foreach ( $order->get_items() as $item ) {
			self::assertInstanceOf( WC_Order_Item_Product::class, $item );
			$products[] = $item->get_product_id();
		}

		$renamed = wc_get_product( $products[0] );
		self::assertInstanceOf( WC_Product::class, $renamed );
		$renamed->set_name( 'Renamed pickle' );
		$renamed->set_regular_price( '999' );
		$renamed->save();
		wp_delete_post( $products[1], true );

		$reloaded = wc_get_order( $order->get_id() );
		self::assertInstanceOf( WC_Order::class, $reloaded );
		$items = self::items( self::resolver( $reloaded )( 'order.items' ) );
		self::assertSame( array( 'Ker Sangri Pickle', '598.00' ), array( $items[0]['name'], $items[0]['total'] ), 'The ordered name and total, not the current product.' );
		self::assertSame( array( 'Lahsun Chutney', null, 0 ), array( $items[1]['name'], $items[1]['sku'], $items[1]['product_id'] ), 'A deleted product leaves the SKU null; WooCommerce clears the stored product ID.' );
	}

	public function test_registered_customers_coupons_shipping_and_unicode_names(): void {
		$user = wp_insert_user(
			array(
				'user_login' => 'synthetic-' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => wp_generate_password( 8, false ) . '@example.com',
			)
		);
		self::assertIsInt( $user );

		$coupon = new WC_Coupon();
		$coupon->set_code( 'diwali' . strtolower( wp_generate_password( 4, false ) ) );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( '50' );
		$coupon->save();

		$order = new WC_Order();
		$order->set_customer_id( $user );
		$order->add_product( self::product( 'मारवाड़ी अचार', '100.5' ), 3 );
		$order->set_shipping_first_name( 'Sita' );
		$order->set_shipping_last_name( 'Devi' );
		$order->set_shipping_address_1( '12 Synthetic Road' );
		$order->set_shipping_city( 'Jaipur' );
		$order->set_shipping_country( 'IN' );
		$order->set_shipping_phone( '9876500000' );
		$order->calculate_totals( false );
		$order->save();
		$order->apply_coupon( $coupon->get_code() );
		$order->save();

		$field = self::resolver( $order );
		self::assertSame( $user, $field( 'order.customer_id' )->raw() );
		self::assertSame( array( $coupon->get_code() ), self::plain( $field( 'order.coupons' ) ) );
		self::assertSame( '301.50', $field( 'order.subtotal' )->raw(), 'Exact sum of the line subtotals.' );
		self::assertSame( '50.00', $field( 'order.discount_total' )->raw() );
		self::assertSame( '251.50', $field( 'order.total' )->raw() );
		self::assertSame( 'Sita Devi', $field( 'order.shipping.full_name' )->raw() );
		self::assertSame( '9876500000', $field( 'order.shipping.phone' )->raw() );
		self::assertSame( '', $field( 'order.shipping.address_2' )->raw() );
		self::assertSame( ValueType::NULL, $field( 'order.paid_at' )->type() );

		$items = self::items( $field( 'order.items' ) );
		self::assertSame( array( 'मारवाड़ी अचार', 3, '301.50' ), array( $items[0]['name'], $items[0]['quantity'], $items[0]['subtotal'] ) );
	}

	public function test_the_international_billing_phone_uses_each_orders_own_country(): void {
		$cases = array(
			array( '2175550142', 'US', '+12175550142' ),
			array( '020 7946 0958', 'GB', '+442079460958' ),
			array( '+91 98765 43210', 'US', '+919876543210' ),
			array( '12345', 'IN', null ),
			array( '', 'IN', null ),
			array( '9876543210', '', null ),
		);
		foreach ( $cases as list( $phone, $country, $expected ) ) {
			$order = new WC_Order();
			$order->set_billing_phone( $phone );
			$order->set_billing_country( $country );
			$order->save();

			$value = self::resolver( $order )( 'order.billing.phone_e164' );
			if ( null === $expected ) {
				self::assertSame( ValueType::NULL, $value->type(), $phone . ' / ' . $country );
			} else {
				self::assertSame( $expected, $value->raw(), $phone . ' / ' . $country );
			}
		}
	}

	public function test_a_paid_order_has_its_payment_time_and_a_deleted_order_is_missing(): void {
		$order = self::pilot_order( 'pending' );
		$order->set_payment_method( 'bacs' );
		$order->payment_complete( 'synthetic-transaction' );

		$field = self::resolver( $order );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', self::text( $field( 'order.paid_at' ) ) );

		$event = ( new OrderSubmitted( new FixedClock() ) )->event( $order );
		self::assertNotNull( $event );
		$order->delete( true );
		self::assertTrue( ( new OrderProvider() )->resolve( 'order.total', new ResolutionContext( $event ) )->is_missing(), 'An order deleted after its event resolves to missing.' );
	}

	public function test_the_definition_exposes_no_protected_or_secret_fields(): void {
		$ids = array();
		foreach ( ( new OrderProvider() )->definition()->fields() as $definition ) {
			$ids[] = $definition->id();
		}

		self::assertCount( 40, $ids );
		foreach ( $ids as $id ) {
			self::assertDoesNotMatchRegularExpression( '/(^|\.)_|meta|password|token|secret|card|session|ip_address|user_agent/', $id );
		}
	}
}
