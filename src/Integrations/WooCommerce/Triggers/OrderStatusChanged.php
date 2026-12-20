<?php
/**
 * Order status changed trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers;

use WPVibes\WebhookCraft\Domain\Contracts\EventFilterInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * `wc.order.status_changed` (ARCHITECTURE.md §6.1), from `woocommerce_order_status_changed`.
 * The old and new statuses come from the hook. Every real transition fires, including the
 * same transition again later; there is no permanent order-and-status dedupe. The optional
 * `from` and `to` options select transitions. A change into `checkout-draft` never fires.
 *
 * `wc.order.completed` and `wc.order.cancelled` are the same adapter with a fixed new status.
 */
class OrderStatusChanged extends OrderTrigger implements EventFilterInterface {

	public const ID = 'wc.order.status_changed';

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
		return __( 'Order status changed', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	protected function description(): string {
		return 'The order moved from one status to another. Each real transition fires, also when repeated; from and to select transitions. Changes into checkout-draft do not fire.';
	}

	/**
	 * The status every event of this trigger moves into, or null for any.
	 */
	protected function into(): ?string {
		return null;
	}

	/**
	 * Options: `from` and `to` status lists, each optional.
	 *
	 * @return array<string, mixed>
	 */
	protected function options_schema(): array {
		$statuses = array(
			'type'     => 'array',
			'items'    => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 40,
			),
			'minItems' => 1,
			'maxItems' => 20,
		);

		return array(
			'type'       => 'object',
			'properties' => array(
				'from' => $statuses + array(
					'title'       => 'From statuses',
					'description' => 'Old statuses that fire, without the wc- prefix, such as pending; any when not set.',
				),
				'to'   => $statuses + array(
					'title'       => 'To statuses',
					'description' => 'New statuses that fire, without the wc- prefix, such as processing; any when not set.',
				),
			),
		);
	}

	/**
	 * Sample statuses: from pending to the order's status, or to this trigger's status.
	 *
	 * @param string $status Status.
	 * @return array{0: string|null, 1: string|null}
	 */
	protected function sample_statuses( string $status ): array {
		$new = $this->into() ?? $status;

		return array( 'pending' === $new ? 'checkout-draft' : 'pending', $new );
	}

	/**
	 * Attaches the hook.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'woocommerce_order_status_changed',
			function ( mixed $order_id, mixed $from = null, mixed $to = null, mixed $order = null ) use ( $sink ): void {
				self::emit_safely( $sink, fn (): ?EventEnvelope => $this->event( $order ?? $order_id, $from, $to ) );
			},
			10,
			4
		);
	}

	/**
	 * The event for a transition, or null when it does not fire.
	 *
	 * @param mixed $order Order or ID.
	 * @param mixed $from  Old status from the hook.
	 * @param mixed $to    New status from the hook.
	 */
	public function event( mixed $order, mixed $from, mixed $to ): ?EventEnvelope {
		$old = self::status( $from );
		$new = self::status( $to );
		if ( null === $old || null === $new || $old === $new || self::DRAFT === $new ) {
			return null;
		}

		$into = $this->into();
		if ( null !== $into && $into !== $new ) {
			return null;
		}

		$order = self::order( $order );

		return null === $order ? null : $this->envelope( $order->get_id(), $old, $new );
	}

	/**
	 * Whether the flow's `from` and `to` selectors accept the transition.
	 *
	 * @param EventEnvelope $event   Event.
	 * @param DataValue     $options Trigger options.
	 */
	public function accepts( EventEnvelope $event, DataValue $options ): bool {
		$selectors = array(
			'from' => 'old_status',
			'to'   => 'new_status',
		);
		foreach ( $selectors as $option => $key ) {
			$selected = ValueType::OBJECT === $options->type() ? $options->object_get( $option ) : DataValue::missing();
			if ( $selected->is_missing() || ValueType::LIST !== $selected->type() ) {
				continue;
			}

			$status   = $event->context[ $key ] ?? null;
			$statuses = array_map( static fn ( DataValue $item ): mixed => self::status( $item->raw() ), $selected->list_items() );
			if ( null === $status || ! in_array( $status->raw(), $statuses, true ) ) {
				return false;
			}
		}

		return true;
	}
}
