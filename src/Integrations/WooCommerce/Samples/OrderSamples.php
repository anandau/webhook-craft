<?php
/**
 * Synthetic order samples.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Samples;

use WPVibes\WebhookCraft\Domain\Data\DataValue;

/**
 * Synthetic orders for previews (ARCHITECTURE.md §14.2, §16 A). They hold no real data and
 * are never read from or written to the store. The pilot sample equals the test fixture
 * `order-1042.synthetic.json`, so a preview with it matches the §16 A payload; shipping and
 * the billing street are absent (missing), and the second item has no SKU (null).
 */
final class OrderSamples {

	public const PILOT = 'synthetic.order.pilot_1042';

	/**
	 * The synthetic order's ID. No order with this ID is read.
	 */
	public const ORDER_ID = 1042;

	/**
	 * Sample IDs with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array( self::PILOT => __( 'Sample order #1042, cash on delivery (synthetic)', 'webhook-craft' ) );
	}

	/**
	 * The order fields of a sample, or null for an unknown ID.
	 *
	 * @param string $sample_id Sample ID.
	 * @return array<string, DataValue>|null
	 */
	public static function fields( string $sample_id ): ?array {
		if ( self::PILOT !== $sample_id ) {
			return null;
		}

		return array(
			'order.id'                   => DataValue::integer( self::ORDER_ID ),
			'order.number'               => DataValue::string( '1042' ),
			'order.status'               => DataValue::string( 'processing' ),
			'order.currency'             => DataValue::string( 'INR' ),
			'order.total'                => DataValue::decimal( '849.00' ),
			'order.subtotal'             => DataValue::decimal( '849.00' ),
			'order.discount_total'       => DataValue::decimal( '0.00' ),
			'order.shipping_total'       => DataValue::decimal( '0.00' ),
			'order.tax_total'            => DataValue::decimal( '0.00' ),
			'order.payment_method'       => DataValue::string( 'cod' ),
			'order.payment_method_title' => DataValue::string( 'Cash on delivery' ),
			'order.created_at'           => DataValue::datetime( '2026-12-16T06:00:00Z' ),
			'order.paid_at'              => DataValue::null(),
			'order.customer_id'          => DataValue::integer( 0 ),
			'order.billing.first_name'   => DataValue::string( 'ramesh' ),
			'order.billing.last_name'    => DataValue::string( 'sharma' ),
			'order.billing.full_name'    => DataValue::string( 'ramesh sharma' ),
			'order.billing.phone'        => DataValue::string( '9876543210' ),
			'order.billing.phone_e164'   => DataValue::string( '+919876543210' ),
			'order.billing.email'        => DataValue::string( 'customer@example.com' ),
			'order.billing.city'         => DataValue::string( 'Jodhpur' ),
			'order.billing.country'      => DataValue::string( 'IN' ),
			'order.coupons'              => DataValue::list_of( array() ),
			'order.items'                => DataValue::list_of(
				array(
					self::item( 1, 501, 'Ker Sangri Pickle', 2, DataValue::string( 'KSP-250' ), '598.00' ),
					self::item( 2, 502, 'Lahsun Chutney', 1, DataValue::null(), '251.00' ),
				)
			),
		);
	}

	/**
	 * One synthetic line item without discount or tax.
	 *
	 * @param int       $id         Line item ID.
	 * @param int       $product_id Product ID.
	 * @param string    $name       Name.
	 * @param int       $quantity   Quantity.
	 * @param DataValue $sku        SKU or null.
	 * @param string    $total      Line total.
	 */
	private static function item( int $id, int $product_id, string $name, int $quantity, DataValue $sku, string $total ): DataValue {
		return DataValue::object_of(
			array(
				'id'           => DataValue::integer( $id ),
				'product_id'   => DataValue::integer( $product_id ),
				'variation_id' => DataValue::integer( 0 ),
				'name'         => DataValue::string( $name ),
				'quantity'     => DataValue::integer( $quantity ),
				'sku'          => $sku,
				'subtotal'     => DataValue::decimal( $total ),
				'total'        => DataValue::decimal( $total ),
				'tax'          => DataValue::decimal( '0.00' ),
			)
		);
	}
}
