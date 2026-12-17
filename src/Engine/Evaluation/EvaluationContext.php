<?php
/**
 * Evaluation context.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * Shared state for one evaluation of conditions and payload (ARCHITECTURE.md §5, §7.2).
 *
 * Freezes the clock once, so every step sees the same instant; carries locale and
 * timezone for transformers; owns the shared budget; accumulates the highest sensitivity of
 * the data that was read; and optionally collects a bounded trace. It has no transport,
 * repository or global access.
 */
final class EvaluationContext {

	private const LOCALE_PATTERN = '/^[a-z]{2,3}(_[A-Z]{2})?\z/';

	/**
	 * Context handed to transformers.
	 *
	 * @var TransformContext
	 */
	private readonly TransformContext $transform_context;

	/**
	 * Highest sensitivity read so far.
	 *
	 * @var Sensitivity
	 */
	private Sensitivity $sensitivity = Sensitivity::STANDARD;

	/**
	 * Constructor.
	 *
	 * @param ClockInterface       $clock    Clock; read once and frozen.
	 * @param string               $locale   Locale, e.g. `en_US` or `hi_IN`.
	 * @param DateTimeZone         $timezone Site timezone.
	 * @param EvaluationBudget     $budget   Shared budget.
	 * @param EvaluationTrace|null $trace    Optional trace collector.
	 * @throws InvalidArgumentException When the locale is malformed.
	 */
	public function __construct(
		ClockInterface $clock,
		string $locale,
		DateTimeZone $timezone,
		private readonly EvaluationBudget $budget,
		private readonly ?EvaluationTrace $trace = null
	) {
		if ( 1 !== preg_match( self::LOCALE_PATTERN, $locale ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_locale' );
		}

		$this->transform_context = new TransformContext( $locale, $timezone, new FrozenClock( $clock->now() ) );
	}

	/**
	 * Context with the default §7.2 budget.
	 *
	 * @param ClockInterface       $clock    Clock.
	 * @param string               $locale   Locale.
	 * @param DateTimeZone         $timezone Timezone.
	 * @param EvaluationTrace|null $trace    Optional trace collector.
	 */
	public static function create( ClockInterface $clock, string $locale, DateTimeZone $timezone, ?EvaluationTrace $trace = null ): self {
		return new self( $clock, $locale, $timezone, new EvaluationBudget(), $trace );
	}

	/**
	 * The frozen evaluation instant.
	 */
	public function now(): DateTimeImmutable {
		return $this->transform_context->clock->now();
	}

	/**
	 * Context for transformers: locale, timezone and the frozen clock.
	 */
	public function transform_context(): TransformContext {
		return $this->transform_context;
	}

	/**
	 * Shared budget.
	 */
	public function budget(): EvaluationBudget {
		return $this->budget;
	}

	/**
	 * Trace collector, when tracing.
	 */
	public function trace(): ?EvaluationTrace {
		return $this->trace;
	}

	/**
	 * Records that data of this sensitivity was read.
	 *
	 * @param Sensitivity $sensitivity Sensitivity.
	 */
	public function note_sensitivity( Sensitivity $sensitivity ): void {
		$this->sensitivity = Sensitivity::highest( $this->sensitivity, $sensitivity );
	}

	/**
	 * Highest sensitivity of the data read so far.
	 */
	public function sensitivity(): Sensitivity {
		return $this->sensitivity;
	}
}
