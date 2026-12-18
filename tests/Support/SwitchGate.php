<?php
/**
 * Switchable send gate.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use WPVibes\WebhookCraft\Application\Execution\SendGateInterface;

/**
 * A send gate a test opens and closes.
 */
final class SwitchGate implements SendGateInterface {

	/**
	 * Constructor.
	 *
	 * @param bool $open Whether sending is allowed.
	 */
	public function __construct( public bool $open = true ) {
	}

	/**
	 * Whether sending is allowed.
	 */
	public function allows(): bool {
		return $this->open;
	}
}
