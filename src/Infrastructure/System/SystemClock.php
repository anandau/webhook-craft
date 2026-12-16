<?php
/**
 * System clock.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\System;

use DateTimeImmutable;
use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Production UTC clock.
 */
final class SystemClock implements ClockInterface {

	/**
	 * Current time in UTC.
	 */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}
