<?php
/**
 * Order completed trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers;

/**
 * `wc.order.completed` (ARCHITECTURE.md §6.1): a transition into `completed`, from the status
 * adapter. Completed means the store marked the order complete, not necessarily shipped.
 */
final class OrderCompleted extends OrderStatusChanged {

	public const ID = 'wc.order.completed';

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
		return __( 'Order completed', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	protected function description(): string {
		return 'The order moved into completed; each such transition fires. Completed is the store\'s status, not necessarily shipment.';
	}

	/**
	 * Always into completed.
	 */
	protected function into(): string {
		return 'completed';
	}

	/**
	 * Options: none; the new status is fixed.
	 *
	 * @return array<string, mixed>
	 */
	protected function options_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}
}
