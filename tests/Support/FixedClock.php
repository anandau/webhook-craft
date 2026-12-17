<?php
/**
 * Fixed clock for tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Clock returning a fixed instant and counting reads.
 */
final class FixedClock implements ClockInterface {

	/**
	 * Number of reads.
	 *
	 * @var int
	 */
	public int $reads = 0;

	/**
	 * Constructor.
	 *
	 * @param string $instant RFC3339 instant.
	 */
	public function __construct( private readonly string $instant = '2026-12-16T06:00:00Z' ) {
	}

	/**
	 * The fixed instant.
	 */
	public function now(): DateTimeImmutable {
		++$this->reads;

		return new DateTimeImmutable( $this->instant, new DateTimeZone( 'UTC' ) );
	}
}
