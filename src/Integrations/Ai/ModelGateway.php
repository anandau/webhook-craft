<?php
/**
 * Model gateway.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

/**
 * Sends one request to a model. The WordPress AI Client adapter is the only implementation
 * that reaches a provider; tests use a fake (ADR-0032 §2).
 */
interface ModelGateway {

	/**
	 * Sends a request and returns the reply.
	 *
	 * @param ModelRequest $request Request.
	 * @throws AiFailure When no reply was received.
	 */
	public function generate( ModelRequest $request ): ModelReply;
}
