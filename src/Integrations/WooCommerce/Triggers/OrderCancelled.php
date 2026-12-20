<?php
/**
 * Order cancelled trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers;

/**
 * `wc.order.cancelled` (ARCHITECTURE.md §6.1): a transition into `cancelled`, from the status
 * adapter, whoever cancelled it.
 */
final class OrderCancelled extends OrderStatusChanged {

	public const ID = 'wc.order.cancelled';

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
		return __( 'Order cancelled', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	protected function description(): string {
		return 'The order moved into cancelled; each such transition fires.';
	}

	/**
	 * Always into cancelled.
	 */
	protected function into(): string {
		return 'cancelled';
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
