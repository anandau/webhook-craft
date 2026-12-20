<?php
/**
 * Order paid trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers;

use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * `wc.order.paid` (ARCHITECTURE.md §6.1): WooCommerce recorded a payment as complete
 * (`woocommerce_payment_complete`). Only payment completion fires: an order put into
 * processing by hand, or a cash-on-delivery order, is not a payment. Gateways that set the
 * status directly instead of completing the payment do not fire (ADR-0025).
 */
final class OrderPaid extends OrderTrigger {

	public const ID = 'wc.order.paid';

	/**
	 * Trigger ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Label.
	 */
	protected function label(): string {
		return __( 'Order paid', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	protected function description(): string {
		return 'WooCommerce completed the payment of the order. Manual status changes and cash on delivery do not fire; gateways that skip payment completion do not fire.';
	}

	/**
	 * Sample statuses: the order's status as new status.
	 *
	 * @param string $status Status.
	 * @return array{0: string|null, 1: string|null}
	 */
	protected function sample_statuses( string $status ): array {
		return array( null, $status );
	}

	/**
	 * Attaches the hook.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'woocommerce_payment_complete',
			function ( mixed $order_id ) use ( $sink ): void {
				self::emit_safely( $sink, fn (): ?EventEnvelope => $this->event( $order_id ) );
			},
			10,
			1
		);
	}

	/**
	 * The event for a completed payment, or null when it does not fire.
	 *
	 * @param mixed $order Order or ID.
	 */
	public function event( mixed $order ): ?EventEnvelope {
		$order = self::order( $order );
		if ( null === $order || self::DRAFT === $order->get_status() ) {
			return null;
		}

		return $this->envelope( $order->get_id(), null, self::status( $order->get_status() ) );
	}
}
