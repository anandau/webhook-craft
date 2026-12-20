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
 * checkout drafts never fire. WooCommerce before 9.x fires the block hook while the order is still
 * a draft and moves it to pending just after, in the same request; such an order fires once it
 * leaves the draft status. One delivery per order and flow: the event's dedupe key is the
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
	 * Orders the block checkout submitted while still drafts, in this request.
	 *
	 * @var array<int, true>
	 */
	private array $submitted_drafts = array();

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
				self::emit_safely( $sink, fn (): ?EventEnvelope => $this->block_submission( $order ) );
			},
			10,
			1
		);
		add_action(
			'woocommerce_order_status_changed',
			function ( mixed $order_id, mixed $from = null, mixed $to = null, mixed $order = null ) use ( $sink ): void {
				self::emit_safely( $sink, fn (): ?EventEnvelope => $this->left_draft( $order ?? $order_id, $from ) );
			},
			10,
			4
		);
	}

	/**
	 * The block checkout's submission: the event, or none yet while the order is still a draft,
	 * which then fires when it leaves the draft status.
	 *
	 * @param mixed $order Order from the hook.
	 */
	public function block_submission( mixed $order ): ?EventEnvelope {
		$order = self::order( $order );
		if ( null !== $order && self::DRAFT === $order->get_status() ) {
			$this->submitted_drafts[ $order->get_id() ] = true;
			return null;
		}

		return $this->event( $order );
	}

	/**
	 * The event of a submitted draft that has just left the draft status, or none for any other
	 * status change.
	 *
	 * @param mixed $order Order from the hook.
	 * @param mixed $from  Old status from the hook.
	 */
	public function left_draft( mixed $order, mixed $from ): ?EventEnvelope {
		$order = self::order( $order );
		if ( null === $order || self::DRAFT !== self::status( $from ) || ! isset( $this->submitted_drafts[ $order->get_id() ] ) ) {
			return null;
		}
		unset( $this->submitted_drafts[ $order->get_id() ] );

		return $this->event( $order );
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
