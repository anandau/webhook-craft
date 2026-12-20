<?php
/**
 * Order submitted trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers;

use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * `wc.order.submitted` (ARCHITECTURE.md §6.1): a customer submitted the checkout, classic
 * (`woocommerce_checkout_order_processed`) or block (`woocommerce_store_api_checkout_order_processed`).
 *
 * It is not a payment event: a cash-on-delivery or failed order is submitted too. Block
 * checkout drafts never fire. One delivery per order and flow: the event's dedupe key is the
 * order, so a repeated hook or a double submit queues nothing new. Orders created in the admin,
 * imported or created through the REST API do not pass the checkout hooks; use the status
 * triggers for them.
 */
final class OrderSubmitted extends OrderTrigger {

	public const ID = 'wc.order.submitted';

	/**
	 * Orders already emitted in this request.
	 *
	 * @var array<int, true>
	 */
	private array $emitted = array();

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
		return __( 'Order submitted at checkout', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	protected function description(): string {
		return 'The customer submitted the classic or block checkout. Not a payment event; checkout drafts never fire; one delivery per order. Admin, imported and REST-created orders do not fire.';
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
	 * Attaches the hooks.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'woocommerce_checkout_order_processed',
			function ( mixed $order_id, mixed $posted = null, mixed $order = null ) use ( $sink ): void {
				self::emit_safely( $sink, fn (): ?EventEnvelope => $this->event( $order ?? $order_id ) );
			},
			10,
			3
		);
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			function ( mixed $order ) use ( $sink ): void {
				self::emit_safely( $sink, fn (): ?EventEnvelope => $this->event( $order ) );
			},
			10,
			1
		);
	}

	/**
	 * The event for a submitted order, or null when it does not fire.
	 *
	 * @param mixed $order Order or ID.
	 */
	public function event( mixed $order ): ?EventEnvelope {
		$order = self::order( $order );
		if ( null === $order || self::DRAFT === $order->get_status() || isset( $this->emitted[ $order->get_id() ] ) ) {
			return null;
		}
		$this->emitted[ $order->get_id() ] = true;

		return $this->envelope( $order->get_id(), null, self::status( $order->get_status() ), 'order:' . $order->get_id() );
	}
}
