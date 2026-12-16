<?php
/**
 * Frozen clock.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use DateTimeImmutable;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Clock that always returns one instant, so every step of an evaluation sees the same
 * "now" and previews are reproducible.
 */
final class FrozenClock implements ClockInterface {

	/**
	 * Constructor.
	 *
	 * @param DateTimeImmutable $now The instant.
	 */
	public function __construct( private readonly DateTimeImmutable $now ) {
	}

	/**
	 * The frozen instant.
	 */
	public function now(): DateTimeImmutable {
		return $this->now;
	}
}
