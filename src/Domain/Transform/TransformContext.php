<?php
/**
 * Transform context.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Transform;

use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Explicit, bounded context for pure transformers: locale, timezone and clock only.
 * Deliberately has no transport, repository or global access (ARCHITECTURE.md §5, §8).
 */
final class TransformContext {

	/**
	 * Constructor.
	 *
	 * @param string         $locale   Locale, e.g. `en_US`.
	 * @param DateTimeZone   $timezone Site timezone.
	 * @param ClockInterface $clock    Clock.
	 */
	public function __construct(
		public readonly string $locale,
		public readonly DateTimeZone $timezone,
		public readonly ClockInterface $clock
	) {
	}
}
