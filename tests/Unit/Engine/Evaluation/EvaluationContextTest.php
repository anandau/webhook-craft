<?php
/**
 * Evaluation context and budget tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Evaluation;

use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationBudget;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationTrace;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Covers the frozen clock, locale, budget limits, sensitivity and trace bounds.
 */
final class EvaluationContextTest extends TestCase {

	public function test_clock_is_read_once_and_frozen(): void {
		$clock   = new FixedClock();
		$context = EvaluationContext::create( $clock, 'hi_IN', new DateTimeZone( 'Asia/Kolkata' ) );

		$first  = $context->now();
		$second = $context->transform_context()->clock->now();

		self::assertSame( 1, $clock->reads );
		self::assertSame( $first, $second, 'Every step sees the same instant object.' );
		self::assertSame( '2026-12-16T06:00:00+00:00', $first->format( DATE_ATOM ) );
		self::assertSame( 'hi_IN', $context->transform_context()->locale );
		self::assertSame( 'Asia/Kolkata', $context->transform_context()->timezone->getName() );
	}

	public function test_rejects_malformed_locales(): void {
		foreach ( array( '', 'en-US', 'EN_us', 'english', 'en_US.UTF-8' ) as $locale ) {
			try {
				EvaluationContext::create( new FixedClock(), $locale, new DateTimeZone( 'UTC' ) );
				self::fail( 'Accepted locale ' . $locale );
			} catch ( InvalidArgumentException $e ) {
				self::assertSame( 'webhook_craft_invalid_locale', $e->getMessage() );
			}
		}
	}

	public function test_default_budget_matches_flow_schema(): void {
		$budget = new EvaluationBudget();
		$path   = Path::root();

		$budget->consume( $path, FlowSchema::MAX_EVALUATION_OPS );
		self::assertSame( FlowSchema::MAX_EVALUATION_OPS, $budget->operations_used() );

		$budget->assert_collection_size( FlowSchema::MAX_LIST_ELEMENTS, $path );

		$this->expectExceptionObject( EvaluationException::at( 'webhook_craft_operation_budget_exceeded', $path ) );
		$budget->consume( $path );
	}

	public function test_collection_limit(): void {
		$path = Path::root()->with( 'payload' );

		try {
			( new EvaluationBudget() )->assert_collection_size( FlowSchema::MAX_LIST_ELEMENTS + 1, $path );
			self::fail( 'Accepted 501 elements.' );
		} catch ( EvaluationException $e ) {
			self::assertSame( 'webhook_craft_collection_too_large', $e->getMessage() );
			self::assertSame( '/payload', $e->pointer );
		}
	}

	public function test_recursion_limit_and_balanced_leave(): void {
		$budget = new EvaluationBudget( 100, 2 );
		$path   = Path::root();

		$budget->enter( $path );
		$budget->enter( $path );
		self::assertSame( 2, $budget->depth() );

		try {
			$budget->enter( $path );
			self::fail( 'Exceeded depth.' );
		} catch ( EvaluationException $e ) {
			self::assertSame( 'webhook_craft_recursion_limit_exceeded', $e->getMessage() );
		}

		self::assertSame( 2, $budget->depth(), 'A failed enter does not count.' );
		$budget->leave();
		$budget->leave();
		$budget->leave();
		self::assertSame( 0, $budget->depth() );
	}

	public function test_rejects_non_positive_limits(): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_invalid_budget' ) );
		new EvaluationBudget( 0 );
	}

	public function test_sensitivity_is_the_maximum_seen(): void {
		$context = EvaluationContext::create( new FixedClock(), 'en_US', new DateTimeZone( 'UTC' ) );

		self::assertSame( Sensitivity::STANDARD, $context->sensitivity() );
		$context->note_sensitivity( Sensitivity::PERSONAL );
		$context->note_sensitivity( Sensitivity::STANDARD );
		self::assertSame( Sensitivity::PERSONAL, $context->sensitivity() );
	}

	public function test_trace_is_bounded(): void {
		$trace = new EvaluationTrace( 2 );
		$path  = Path::root();

		$trace->record( $path, 'a' );
		$trace->record( $path->with( 'x' ), 'b', array( 'code' => 'webhook_craft_x' ) );
		self::assertFalse( $trace->is_truncated() );

		$trace->record( $path, 'c' );
		self::assertTrue( $trace->is_truncated() );
		self::assertCount( 2, $trace->entries() );
		self::assertSame( '/x', $trace->entries()[1]['pointer'] );
		self::assertNull( EvaluationContext::create( new FixedClock(), 'en_US', new DateTimeZone( 'UTC' ) )->trace() );
	}
}
