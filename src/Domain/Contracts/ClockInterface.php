<?php
/**
 * Clock contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use DateTimeImmutable;

/**
 * Injected time source, so time-dependent behavior is deterministic in tests.
 */
interface ClockInterface {

	/**
	 * Current time in UTC.
	 */
	public function now(): DateTimeImmutable;
}
