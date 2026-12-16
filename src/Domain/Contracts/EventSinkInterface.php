<?php
/**
 * Event sink contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * Receives normalized events from trigger adapters. Implementations must never perform
 * outbound HTTP on this path (ARCHITECTURE.md §3).
 */
interface EventSinkInterface {

	/**
	 * Accepts an event.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function emit( EventEnvelope $event ): void;
}
