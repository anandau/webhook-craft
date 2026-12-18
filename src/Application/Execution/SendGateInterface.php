<?php
/**
 * Send gate contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * Whether this site may send at all right now (ARCHITECTURE.md §12, staging and cloning;
 * decision D23). When it may not, deliveries wait: they are neither claimed nor failed.
 */
interface SendGateInterface {

	/**
	 * Whether sending is allowed.
	 */
	public function allows(): bool;
}
