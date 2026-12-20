<?php
/**
 * Access to real orders as preview samples.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce;

use WC_Order;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderTrigger;

/**
 * Real orders as preview samples (ADR-0025). A user may use an order only with WooCommerce's
 * order-editing capabilities, `edit_shop_orders` and `edit_others_shop_orders`, which
 * WooCommerce checks on its own order screens in both storage modes; WooCommerce has no
 * per-order owner among staff. Personal values stay withheld unless the user reveals them
 * with `webhook_craft_view_sensitive`, as for posts.
 */
final class OrderAccess {

	/**
	 * Whether the current user may use this order as a sample.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function can_use( int $order_id ): bool {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_others_shop_orders' ) ) {
			return false;
		}

		$order = wc_get_order( $order_id );

		return $order instanceof WC_Order && OrderTrigger::DRAFT !== $order->get_status();
	}

	/**
	 * The most recent orders the current user may use, by ID and label, never with personal
	 * data in the label.
	 *
	 * @param int $limit Most orders listed.
	 * @return list<array{id: int, label: string}>
	 */
	public static function recent( int $limit ): array {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_others_shop_orders' ) ) {
			return array();
		}

		$statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-' . OrderTrigger::DRAFT ) ) );
		$orders   = wc_get_orders(
			array(
				'limit'   => $limit,
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
				'status'  => $statuses,
			)
		);

		$list = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order ) {
				$list[] = array(
					'id'    => $order->get_id(),
					'label' => sprintf(
						/* translators: 1: order number, 2: order status. */
						__( 'Order #%1$s (%2$s)', 'webhook-craft' ),
						$order->get_order_number(),
						wc_get_order_status_name( $order->get_status() )
					),
				);
			}
		}

		return $list;
	}
}
