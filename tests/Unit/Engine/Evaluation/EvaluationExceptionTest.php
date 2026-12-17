<?php
/**
 * Evaluation exception factory tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Evaluation;

use Error;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;

/**
 * The factories keep only stable codes and structural locations (decision D5, PR #16).
 */
final class EvaluationExceptionTest extends TestCase {

	public function test_only_the_factories_create_instances(): void {
		self::assertTrue( ( new ReflectionMethod( EvaluationException::class, '__construct' ) )->isPrivate() );
	}

	public function test_a_stable_code_is_kept_with_its_pointer(): void {
		$e = EvaluationException::at( 'webhook_craft_unknown_field', Path::root()->with( 'payload' )->with( 0 ) );

		self::assertSame( 'webhook_craft_unknown_field', $e->getMessage() );
		self::assertSame( '/payload/0', $e->pointer );
		self::assertNull( $e->getPrevious() );
	}

	public function test_anything_else_becomes_the_generic_code(): void {
		foreach ( array( 'secret 9876543210', '', 'webhook_craft_', 'webhook_craft_A', 'webhook_craft_x y', "webhook_craft_x\n", 'webhook_craft__x', 'other_code' ) as $index => $text ) {
			self::assertSame( EvaluationException::GENERIC_CODE, EvaluationException::at( $text, Path::root() )->getMessage(), 'Candidate ' . $index );
		}
	}

	public function test_a_cause_keeps_only_a_stable_code_and_is_not_chained(): void {
		$path = Path::root()->with( 'transforms' )->with( 1 );

		$coded = EvaluationException::from( new RuntimeException( 'webhook_craft_custom_failure' ), 'webhook_craft_transform_failed', $path );
		self::assertSame( 'webhook_craft_custom_failure', $coded->getMessage() );
		self::assertSame( '/transforms/1', $coded->pointer );
		self::assertNull( $coded->getPrevious() );

		self::assertSame( 'webhook_craft_transform_failed', EvaluationException::from( new RuntimeException( 'secret 9876543210' ), 'webhook_craft_transform_failed', $path )->getMessage() );
		self::assertSame( 'webhook_craft_transform_failed', EvaluationException::from( new Error( 'webhook_craft_looks_like_a_code' ), 'webhook_craft_transform_failed', $path )->getMessage(), 'Engine errors are never trusted.' );
	}

	public function test_raise_throws_the_built_exception(): void {
		try {
			EvaluationException::raise( 'webhook_craft_empty_group', Path::root()->with( 'conditions' ) );
		} catch ( EvaluationException $e ) {
			self::assertSame( 'webhook_craft_empty_group@/conditions', $e->getMessage() . '@' . $e->pointer );

			return;
		}
	}
}
