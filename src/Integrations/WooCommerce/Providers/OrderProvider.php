<?php
/**
 * Order data provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Providers;

use InvalidArgumentException;
use WC_DateTime;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\PhoneNormalize;

/**
 * `order.*`, `order.billing.*` and `order.shipping.*` (ARCHITECTURE.md §6.2), read through
 * WooCommerce's CRUD objects only, so they are the same with HPOS on and off (ADR-0025).
 *
 * - Money is decimal text at the store's price decimals, rounded half up from the stored
 *   text, never through a float. `order.subtotal` is the exact sum of the line subtotals.
 * - `order.number` is text (it may be filtered); `order.customer_id` is 0 for a guest.
 * - Line items carry the stored name, quantity and totals, the facts of the transaction.
 *   The SKU is read from the product now and is null when the product is deleted or has
 *   none.
 * - Shipping fields are null when the order has no shipping address.
 * - No metadata, protected (`_`) keys, payment credentials or options are exposed.
 *
 * The order is read once per event and reused for every field and flow of that event.
 */
final class OrderProvider implements DataProviderInterface {

	private const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'full_name', 'company', 'phone', 'email', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * The billing phone in E.164, read with the order's billing country (D89).
	 */
	public const BILLING_PHONE_E164 = 'order.billing.phone_e164';

	private const SHIPPING_FIELDS = array( 'first_name', 'last_name', 'full_name', 'company', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * The event whose order is held, by event ID.
	 *
	 * @var string|null
	 */
	private ?string $held_event = null;

	/**
	 * The held order, or null when it could not be read.
	 *
	 * @var WC_Order|null
	 */
	private ?WC_Order $held_order = null;

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		$standard = Sensitivity::STANDARD;
		$personal = Sensitivity::PERSONAL;

		$fields = array(
			new FieldDefinition( 'order.id', __( 'Order ID', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
			new FieldDefinition( 'order.number', __( 'Order number', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			new FieldDefinition( 'order.status', __( 'Order status', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			new FieldDefinition( 'order.currency', __( 'Currency', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			new FieldDefinition( 'order.total', __( 'Total', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'order.subtotal', __( 'Subtotal', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'order.discount_total', __( 'Discount total', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'order.shipping_total', __( 'Shipping total', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'order.tax_total', __( 'Tax total', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'order.payment_method', __( 'Payment method', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			new FieldDefinition( 'order.payment_method_title', __( 'Payment method title', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			new FieldDefinition( 'order.created_at', __( 'Created at', 'webhook-craft' ), ValueType::DATETIME, false, $standard ),
			new FieldDefinition( 'order.paid_at', __( 'Paid at', 'webhook-craft' ), ValueType::DATETIME, true, $standard ),
			new FieldDefinition( 'order.customer_id', __( 'Customer ID (0 for a guest)', 'webhook-craft' ), ValueType::INTEGER, false, $personal ),
			new FieldDefinition( 'order.coupons', __( 'Coupon codes', 'webhook-craft' ), ValueType::LIST, false, $standard, '', null, ValueType::STRING ),
			new FieldDefinition( 'order.items', __( 'Line items', 'webhook-craft' ), ValueType::LIST, false, $standard, '', self::item_schema() ),
		);

		foreach ( self::ADDRESS_FIELDS as $key ) {
			$fields[] = new FieldDefinition( 'order.billing.' . $key, self::address_label( 'billing', $key ), ValueType::STRING, false, $personal );
		}
		$fields[] = new FieldDefinition( self::BILLING_PHONE_E164, __( 'Billing phone (international format)', 'webhook-craft' ), ValueType::STRING, true, $personal, __( 'The billing phone in E.164, such as +919876543210, read with the order\'s own billing country. Null when the number is empty or not valid.', 'webhook-craft' ) );
		foreach ( self::SHIPPING_FIELDS as $key ) {
			$fields[] = new FieldDefinition( 'order.shipping.' . $key, self::address_label( 'shipping', $key ), ValueType::STRING, true, $personal );
		}

		return new ProviderDefinition( 'order', __( 'Order', 'webhook-craft' ), $fields );
	}

	/**
	 * Line item fields, referenced as `item.<id>` inside a map or filter.
	 *
	 * @return list<FieldDefinition>
	 */
	public static function item_schema(): array {
		$standard = Sensitivity::STANDARD;

		return array(
			new FieldDefinition( 'id', __( 'Line item ID', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
			new FieldDefinition( 'product_id', __( 'Product ID', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
			new FieldDefinition( 'variation_id', __( 'Variation ID (0 when none)', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
			new FieldDefinition( 'name', __( 'Name as ordered', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			new FieldDefinition( 'quantity', __( 'Quantity', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
			new FieldDefinition( 'sku', __( 'Current product SKU (null when the product is deleted or has none)', 'webhook-craft' ), ValueType::STRING, true, $standard ),
			new FieldDefinition( 'subtotal', __( 'Subtotal before discounts', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'total', __( 'Total after discounts', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
			new FieldDefinition( 'tax', __( 'Tax', 'webhook-craft' ), ValueType::DECIMAL, false, $standard ),
		);
	}

	/**
	 * Whether the event names an order.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return null !== self::order_id( $event );
	}

	/**
	 * Resolves a field; missing when the order no longer exists.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 * @throws InvalidArgumentException When a stored amount is not a decimal number.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$order = $this->order( $context->event );
		if ( null === $order ) {
			return DataValue::missing();
		}

		if ( self::BILLING_PHONE_E164 === $field_id ) {
			$e164 = PhoneNormalize::e164( self::address_part( $order, 'billing', 'phone' ), strtoupper( self::address_part( $order, 'billing', 'country' ) ) );

			return null === $e164 ? DataValue::null() : DataValue::string( $e164 );
		}
		if ( str_starts_with( $field_id, 'order.billing.' ) ) {
			return self::address( $order, 'billing', substr( $field_id, 14 ) );
		}
		if ( str_starts_with( $field_id, 'order.shipping.' ) ) {
			return self::address( $order, 'shipping', substr( $field_id, 15 ) );
		}

		switch ( $field_id ) {
			case 'order.id':
				return DataValue::integer( $order->get_id() );
			case 'order.number':
				return DataValue::string( (string) $order->get_order_number() );
			case 'order.status':
				return DataValue::string( $order->get_status() );
			case 'order.currency':
				return DataValue::string( $order->get_currency() );
			case 'order.total':
				return self::money( $order->get_total() );
			case 'order.subtotal':
				$sum = '0';
				foreach ( self::line_items( $order ) as $item ) {
					$sum = DecimalMath::add( $sum, self::decimal_text( $item->get_subtotal() ) );
				}

				return self::money( $sum );
			case 'order.discount_total':
				return self::money( $order->get_discount_total() );
			case 'order.shipping_total':
				return self::money( $order->get_shipping_total() );
			case 'order.tax_total':
				return self::money( $order->get_total_tax() );
			case 'order.payment_method':
				return DataValue::string( $order->get_payment_method() );
			case 'order.payment_method_title':
				return DataValue::string( $order->get_payment_method_title() );
			case 'order.created_at':
				$created = $order->get_date_created();

				return null === $created ? DataValue::missing() : self::utc( $created );
			case 'order.paid_at':
				$paid = $order->get_date_paid();

				return null === $paid ? DataValue::null() : self::utc( $paid );
			case 'order.customer_id':
				return DataValue::integer( $order->get_customer_id() );
			case 'order.coupons':
				return DataValue::list_of( array_map( static fn ( mixed $code ): DataValue => DataValue::string( (string) $code ), array_values( $order->get_coupon_codes() ) ) );
			case 'order.items':
				return DataValue::list_of( array_map( array( self::class, 'item' ), self::line_items( $order ) ) );
		}

		return DataValue::missing();
	}

	/**
	 * The event's order, read once per event; null when it no longer exists.
	 *
	 * @param EventEnvelope $event Event.
	 */
	private function order( EventEnvelope $event ): ?WC_Order {
		if ( $this->held_event !== $event->event_id ) {
			$id               = self::order_id( $event );
			$order            = null === $id ? false : wc_get_order( $id );
			$this->held_order = $order instanceof WC_Order ? $order : null;
			$this->held_event = $event->event_id;
		}

		return $this->held_order;
	}

	/**
	 * The order's product line items, in order.
	 *
	 * @param WC_Order $order Order.
	 * @return list<WC_Order_Item_Product>
	 */
	private static function line_items( WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * One line item.
	 *
	 * @param WC_Order_Item_Product $item Line item.
	 */
	private static function item( WC_Order_Item_Product $item ): DataValue {
		$product = $item->get_product();
		$sku     = $product instanceof WC_Product ? $product->get_sku() : '';

		return DataValue::object_of(
			array(
				'id'           => DataValue::integer( $item->get_id() ),
				'product_id'   => DataValue::integer( $item->get_product_id() ),
				'variation_id' => DataValue::integer( $item->get_variation_id() ),
				'name'         => DataValue::string( $item->get_name() ),
				'quantity'     => DataValue::integer( $item->get_quantity() ),
				'sku'          => '' === $sku ? DataValue::null() : DataValue::string( $sku ),
				'subtotal'     => self::money( $item->get_subtotal() ),
				'total'        => self::money( $item->get_total() ),
				'tax'          => self::money( $item->get_total_tax() ),
			)
		);
	}

	/**
	 * A billing or shipping field. Shipping fields are null when the order has no shipping
	 * address; the full name joins the first and last names with a space.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  `billing` or `shipping`.
	 * @param string   $key   Field key.
	 */
	private static function address( WC_Order $order, string $type, string $key ): DataValue {
		$keys = 'billing' === $type ? self::ADDRESS_FIELDS : self::SHIPPING_FIELDS;
		if ( ! in_array( $key, $keys, true ) ) {
			return DataValue::missing();
		}

		if ( 'shipping' === $type && ! $order->has_shipping_address() ) {
			return DataValue::null();
		}

		if ( 'full_name' === $key ) {
			$first = self::address_part( $order, $type, 'first_name' );
			$last  = self::address_part( $order, $type, 'last_name' );

			return DataValue::string( '' === $first || '' === $last ? $first . $last : $first . ' ' . $last );
		}

		return DataValue::string( self::address_part( $order, $type, $key ) );
	}

	/**
	 * One stored address part, through its CRUD getter.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  `billing` or `shipping`.
	 * @param string   $key   Field key.
	 */
	private static function address_part( WC_Order $order, string $type, string $key ): string {
		$getter = 'get_' . $type . '_' . $key;
		if ( ! method_exists( $order, $getter ) ) {
			return '';
		}

		$value = $order->{$getter}();

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Money at the store's price decimals, rounded half up from its exact text.
	 *
	 * @param mixed $amount Stored amount: decimal text, or a number from a getter.
	 * @throws InvalidArgumentException When it is not a decimal number.
	 */
	private static function money( mixed $amount ): DataValue {
		return DataValue::decimal( DecimalMath::round( self::decimal_text( $amount ), max( 0, min( 10, wc_get_price_decimals() ) ), DecimalMath::HALF_UP ) );
	}

	/**
	 * Canonical decimal text of a stored amount. An empty amount is zero.
	 *
	 * @param mixed $amount Amount.
	 * @throws InvalidArgumentException When it is not a decimal number.
	 */
	private static function decimal_text( mixed $amount ): string {
		if ( is_int( $amount ) ) {
			return (string) $amount;
		}
		if ( is_float( $amount ) ) {
			// Only getters that sum floats return one; 10 fractional digits keep every stored digit of a price.
			$amount = rtrim( rtrim( number_format( $amount, 10, '.', '' ), '0' ), '.' );
		}
		if ( ! is_string( $amount ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_amount' );
		}

		$text = trim( $amount );
		if ( '' === $text ) {
			return '0';
		}
		if ( 1 !== preg_match( '/^(-?)(\d+)(?:\.(\d+))?\z/', $text, $parts ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_amount' );
		}

		$whole    = ltrim( $parts[2], '0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = $parts[3] ?? '';
		$sign     = '-' === $parts[1] && ( '0' !== $whole || '' !== trim( $fraction, '0' ) ) ? '-' : '';

		return $sign . $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}

	/**
	 * A WooCommerce date in UTC.
	 *
	 * @param WC_DateTime $date Date.
	 */
	private static function utc( WC_DateTime $date ): DataValue {
		return DataValue::datetime( gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() ) );
	}

	/**
	 * A field label.
	 *
	 * @param string $type `billing` or `shipping`.
	 * @param string $key  Field key.
	 */
	private static function address_label( string $type, string $key ): string {
		$labels = array(
			'first_name' => __( 'first name', 'webhook-craft' ),
			'last_name'  => __( 'last name', 'webhook-craft' ),
			'full_name'  => __( 'full name', 'webhook-craft' ),
			'company'    => __( 'company', 'webhook-craft' ),
			'phone'      => __( 'phone', 'webhook-craft' ),
			'email'      => __( 'email', 'webhook-craft' ),
			'address_1'  => __( 'address line 1', 'webhook-craft' ),
			'address_2'  => __( 'address line 2', 'webhook-craft' ),
			'city'       => __( 'city', 'webhook-craft' ),
			'state'      => __( 'state', 'webhook-craft' ),
			'postcode'   => __( 'postcode', 'webhook-craft' ),
			'country'    => __( 'country', 'webhook-craft' ),
		);

		return sprintf(
			/* translators: %s: address field, such as "phone". */
			'billing' === $type ? __( 'Billing %s', 'webhook-craft' ) : __( 'Shipping %s', 'webhook-craft' ),
			$labels[ $key ] ?? $key
		);
	}

	/**
	 * The ID of the event's order entity, or null.
	 *
	 * @param EventEnvelope $event Event.
	 */
	private static function order_id( EventEnvelope $event ): ?int {
		foreach ( $event->entities as $entity ) {
			if ( 'order' === $entity->type ) {
				return $entity->id;
			}
		}

		return null;
	}
}
