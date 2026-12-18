<?php
/**
 * Transport contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * Sends one request. Implementations follow ARCHITECTURE.md §10: no redirects, TLS checked,
 * bounded time and response size, the endpoint policy applied again before sending. They
 * must not throw for network outcomes: those are results. Checkpoint 2C has only a test
 * fake; the WordPress transport comes in checkpoint 2D (decision D22).
 */
interface TransportInterface {

	/**
	 * Sends the request.
	 *
	 * @param OutboundRequest $request Request.
	 */
	public function send( OutboundRequest $request ): TransportResult;
}
