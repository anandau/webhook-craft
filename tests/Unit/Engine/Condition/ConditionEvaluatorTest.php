<?php
/**
 * Condition evaluator and operator tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Condition;

use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Engine\Condition\ConditionEvaluator;
use WPVibes\WebhookCraft\Engine\Condition\CoreOperators;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationBudget;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Tests\Support\CoreCatalog;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Covers ARCHITECTURE.md §9: type-strict operators, missing semantics, decimal and datetime
 * comparison, short-circuit groups, runtime operand checks and the budget.
 *
 * Operand nodes here are literals, `{"kind":"missing"}` for a missing value and
 * `{"kind":"typed","type":…,"value":…}` for decimals and datetimes, which configuration JSON
 * cannot express directly. The node compiler (1C) supplies real operands.
 */
final class ConditionEvaluatorTest extends TestCase {

	private const MISSING = '{"kind":"missing"}';

	/**
	 * Operand nodes evaluated so far, by pointer.
	 *
	 * @var list<string>
	 */
	private array $evaluated = array();

	/**
	 * Evaluates a condition.
	 *
	 * @param string                $json   Group or rule JSON.
	 * @param EvaluationBudget|null $budget Budget.
	 */
	private function evaluate( string $json, ?EvaluationBudget $budget = null ): bool {
		$context  = new EvaluationContext( new FixedClock(), 'en_US', new DateTimeZone( 'UTC' ), $budget ?? new EvaluationBudget() );
		$operands = function ( DataValue $node, Path $path ): DataValue {
			$this->evaluated[] = $path->to_pointer();
			$kind              = $node->object_get( 'kind' )->raw();
			if ( 'missing' === $kind ) {
				return DataValue::missing();
			}
			if ( 'typed' === $kind ) {
				$text = $node->object_get( 'value' )->raw();
				if ( ! is_string( $text ) ) {
					self::fail( 'Typed operands are written as text.' );
				}

				return 'decimal' === $node->object_get( 'type' )->raw() ? DataValue::decimal( $text ) : DataValue::datetime( $text );
			}

			return $node->object_get( 'value' );
		};

		return ( new ConditionEvaluator( CoreCatalog::create() ) )->evaluate( StrictJsonDecoder::for_configuration()->decode( $json ), Path::root()->with( 'conditions' ), $operands, $context );
	}

	/**
	 * The `code@pointer` of a failing condition.
	 *
	 * @param string $json Condition JSON.
	 */
	private function failure( string $json ): string {
		try {
			$this->evaluate( $json );
		} catch ( EvaluationException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( 'The condition did not fail.' );
	}

	/**
	 * A rule.
	 *
	 * @param string      $left     Left operand JSON.
	 * @param string      $operator Operator.
	 * @param string|null $right    Right operand JSON.
	 */
	private static function rule( string $left, string $operator, ?string $right = null ): string {
		return '{"kind":"rule","left":' . $left . ',"operator":"' . $operator . '"' . ( null === $right ? '' : ',"right":' . $right ) . '}';
	}

	/**
	 * A literal operand.
	 *
	 * @param string $json Value JSON.
	 */
	private static function lit( string $json ): string {
		return '{"kind":"literal","value":' . $json . '}';
	}

	/**
	 * A typed operand.
	 *
	 * @param string $type  `decimal` or `datetime`.
	 * @param string $value Text.
	 */
	private static function typed( string $type, string $value ): string {
		return '{"kind":"typed","type":"' . $type . '","value":"' . $value . '"}';
	}

	/**
	 * Operator cases.
	 *
	 * @return iterable<string, array{0: string, 1: bool}>
	 */
	public static function operator_cases(): iterable {
		yield 'equals strings' => array( self::rule( self::lit( '"cod"' ), 'equals', self::lit( '"cod"' ) ), true );
		yield 'equals case-sensitive' => array( self::rule( self::lit( '"cod"' ), 'equals', self::lit( '"COD"' ) ), false );
		yield 'equals decimals by value' => array( self::rule( self::typed( 'decimal', '849.0' ), 'equals', self::typed( 'decimal', '849.00' ) ), true );
		yield 'equals null null' => array( self::rule( self::lit( 'null' ), 'equals', self::lit( 'null' ) ), true );
		yield 'equals null value' => array( self::rule( self::lit( 'null' ), 'equals', self::lit( '"x"' ) ), false );
		yield 'equals false zero' => array( self::rule( self::lit( 'false' ), 'equals', self::lit( 'false' ) ), true );
		yield 'not_equals' => array( self::rule( self::lit( '1' ), 'not_equals', self::lit( '2' ) ), true );
		yield 'not_equals null value' => array( self::rule( self::lit( '"x"' ), 'not_equals', self::lit( 'null' ) ), true );
		yield 'gt integers' => array( self::rule( self::lit( '10' ), 'gt', self::lit( '9' ) ), true );
		yield 'gt decimals exact' => array( self::rule( self::typed( 'decimal', '0.30000000000000000001' ), 'gt', self::typed( 'decimal', '0.3' ) ), true );
		yield 'gte equal decimals' => array( self::rule( self::typed( 'decimal', '500' ), 'gte', self::typed( 'decimal', '500.00' ) ), true );
		yield 'lt not lexicographic' => array( self::rule( self::lit( '9' ), 'lt', self::lit( '10' ) ), true );
		yield 'lte datetimes by instant' => array( self::rule( self::typed( 'datetime', '2026-12-16T11:30:00+05:30' ), 'lte', self::typed( 'datetime', '2026-12-16T06:00:00Z' ) ), true );
		yield 'lt datetimes' => array( self::rule( self::typed( 'datetime', '2026-12-16T11:30:00+05:30' ), 'lt', self::typed( 'datetime', '2026-12-16T06:00:00Z' ) ), false );
		yield 'contains' => array( self::rule( self::lit( '"Ker Sangri"' ), 'contains', self::lit( '"Sang"' ) ), true );
		yield 'contains case-sensitive' => array( self::rule( self::lit( '"Ker Sangri"' ), 'contains', self::lit( '"sang"' ) ), false );
		yield 'starts_with' => array( self::rule( self::lit( '"मारवाड़ी"' ), 'starts_with', self::lit( '"मार"' ) ), true );
		yield 'ends_with' => array( self::rule( self::lit( '"order-1042"' ), 'ends_with', self::lit( '"1042"' ) ), true );
		yield 'in' => array( self::rule( self::lit( '"cod"' ), 'in', self::lit( '["upi","cod"]' ) ), true );
		yield 'in type-strict' => array( self::rule( self::lit( '1' ), 'in', self::lit( '["1",true]' ) ), false );
		yield 'in null element' => array( self::rule( self::lit( 'null' ), 'in', self::lit( '[null]' ) ), true );
		yield 'not_in' => array( self::rule( self::lit( '"card"' ), 'not_in', self::lit( '["upi","cod"]' ) ), true );
		yield 'not_in empty list' => array( self::rule( self::lit( '"card"' ), 'not_in', self::lit( '[]' ) ), true );
		yield 'exists null' => array( self::rule( self::lit( 'null' ), 'exists' ), true );
		yield 'exists empty string' => array( self::rule( self::lit( '""' ), 'exists' ), true );
		yield 'is_null' => array( self::rule( self::lit( 'null' ), 'is_null' ), true );
		yield 'is_null empty' => array( self::rule( self::lit( '""' ), 'is_null' ), false );
		yield 'is_empty string' => array( self::rule( self::lit( '""' ), 'is_empty' ), true );
		yield 'is_empty list' => array( self::rule( self::lit( '[]' ), 'is_empty' ), true );
		yield 'is_empty object' => array( self::rule( self::lit( '{}' ), 'is_empty' ), true );
		yield 'is_empty zero' => array( self::rule( self::lit( '0' ), 'is_empty' ), false );
		yield 'is_empty false' => array( self::rule( self::lit( 'false' ), 'is_empty' ), false );
		yield 'is_empty null' => array( self::rule( self::lit( 'null' ), 'is_empty' ), false );
		yield 'is_empty whitespace' => array( self::rule( self::lit( '" "' ), 'is_empty' ), false );
		yield 'is_true' => array( self::rule( self::lit( 'true' ), 'is_true' ), true );
		yield 'is_true null' => array( self::rule( self::lit( 'null' ), 'is_true' ), false );
		yield 'is_false' => array( self::rule( self::lit( 'false' ), 'is_false' ), true );
		yield 'is_false null' => array( self::rule( self::lit( 'null' ), 'is_false' ), false );
	}

	/**
	 * Evaluates each operator.
	 *
	 * @param string $rule     Rule JSON.
	 * @param bool   $expected Outcome.
	 */
	#[DataProvider( 'operator_cases' )]
	public function test_operators( string $rule, bool $expected ): void {
		self::assertSame( $expected, $this->evaluate( $rule ) );
	}

	public function test_missing_makes_every_operator_false(): void {
		foreach ( CoreOperators::all() as $operator ) {
			$definition = $operator->definition();
			$id         = $definition->id();
			$present    = self::present( $definition );

			if ( $definition->requires_right() ) {
				self::assertFalse( $this->evaluate( self::rule( self::MISSING, $id, $present['right'] ) ), $id . ' with missing left.' );
				self::assertFalse( $this->evaluate( self::rule( $present['left'], $id, self::MISSING ) ), $id . ' with missing right.' );
			} else {
				self::assertFalse( $this->evaluate( self::rule( self::MISSING, $id ) ), $id . ' with missing operand.' );
			}
		}
	}

	public function test_a_missing_left_operand_skips_the_right_one(): void {
		$this->evaluated = array();
		self::assertFalse( $this->evaluate( self::rule( self::MISSING, 'equals', self::lit( '1' ) ) ) );
		self::assertSame( array( '/conditions/left' ), $this->evaluated );
	}

	public function test_groups_short_circuit(): void {
		$false = self::rule( self::lit( '1' ), 'equals', self::lit( '2' ) );
		$true  = self::rule( self::lit( '1' ), 'equals', self::lit( '1' ) );
		$fails = self::rule( self::lit( '"x"' ), 'gt', self::lit( '1' ) );

		self::assertFalse( $this->evaluate( '{"kind":"group","mode":"all","children":[' . $false . ',' . $fails . ']}' ), 'all stops at the first false.' );
		self::assertTrue( $this->evaluate( '{"kind":"group","mode":"any","children":[' . $true . ',' . $fails . ']}' ), 'any stops at the first true.' );
		self::assertTrue( $this->evaluate( '{"kind":"group","mode":"all","children":[' . $true . ',{"kind":"group","mode":"any","children":[' . $false . ',' . $true . ']}]}' ) );
		self::assertFalse( $this->evaluate( '{"kind":"group","mode":"any","children":[' . $false . ',{"kind":"group","mode":"all","children":[' . $true . ',' . $false . ']}]}' ) );
		self::assertSame( 'webhook_craft_operand_type_mismatch@/conditions/children/1/left', $this->failure( '{"kind":"group","mode":"all","children":[' . $true . ',' . $fails . ']}' ), 'Evaluated children can fail.' );
	}

	public function test_runtime_operand_checks(): void {
		self::assertSame( 'webhook_craft_operands_incompatible@/conditions', $this->failure( self::rule( self::lit( '"5"' ), 'equals', self::lit( '5' ) ) ) );
		self::assertSame( 'webhook_craft_operands_incompatible@/conditions', $this->failure( self::rule( self::lit( '5' ), 'gt', self::typed( 'decimal', '4.5' ) ) ), 'No integer-decimal coercion.' );
		self::assertSame( 'webhook_craft_operand_type_mismatch@/conditions/left', $this->failure( self::rule( self::lit( 'null' ), 'gt', self::lit( '1' ) ) ), 'Null is not ordered.' );
		self::assertSame( 'webhook_craft_operand_type_mismatch@/conditions/left', $this->failure( self::rule( self::lit( '[1]' ), 'equals', self::lit( '[1]' ) ) ) );
		self::assertSame( 'webhook_craft_operand_type_mismatch@/conditions/right', $this->failure( self::rule( self::lit( '1' ), 'in', self::lit( '1' ) ) ) );
		self::assertSame( 'webhook_craft_operand_type_mismatch@/conditions/left', $this->failure( self::rule( self::lit( '1' ), 'is_true' ) ) );
		self::assertSame( 'webhook_craft_operand_type_mismatch@/conditions/left', $this->failure( self::rule( self::lit( '["a"]' ), 'contains', self::lit( '"a"' ) ) ), 'contains is for strings; use in.' );
		self::assertSame( 'webhook_craft_unknown_operator@/conditions/operator', $this->failure( self::rule( self::lit( '1' ), 'matches', self::lit( '1' ) ) ) );
		self::assertSame( 'webhook_craft_empty_group@/conditions', $this->failure( '{"kind":"group","mode":"all","children":[]}' ) );
	}

	public function test_rules_and_groups_use_the_shared_budget(): void {
		$rule  = self::rule( self::lit( '1' ), 'equals', self::lit( '1' ) );
		$group = '{"kind":"group","mode":"all","children":[' . $rule . ',' . $rule . ',' . $rule . ']}';

		$budget = new EvaluationBudget( 10 );
		$this->evaluate( $group, $budget );
		self::assertSame( 3, $budget->operations_used() );
		self::assertSame( 0, $budget->depth(), 'Group depth is released.' );

		try {
			$this->evaluate( $group, new EvaluationBudget( 2 ) );
			self::fail( 'Budget not enforced.' );
		} catch ( EvaluationException $e ) {
			self::assertSame( 'webhook_craft_operation_budget_exceeded', $e->getMessage() );
			self::assertSame( '/conditions/children/2', $e->pointer );
		}
	}

	public function test_operator_contracts(): void {
		$ids = array();
		foreach ( CoreOperators::all() as $operator ) {
			$definition = $operator->definition();
			$ids[]      = $definition->id();
			self::assertNotContains( ValueType::JSON_NUMBER, $definition->left_types() );
		}

		self::assertSame( array( 'equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'contains', 'starts_with', 'ends_with', 'in', 'not_in', 'exists', 'is_null', 'is_empty', 'is_true', 'is_false' ), $ids, 'The §9 operator list.' );
	}

	/**
	 * Present left and right operands that satisfy an operator's contract.
	 *
	 * @param OperatorDefinition $definition Definition.
	 * @return array{left: string, right: string}
	 */
	private static function present( OperatorDefinition $definition ): array {
		if ( in_array( $definition->id(), array( 'contains', 'starts_with', 'ends_with' ), true ) ) {
			return array(
				'left'  => self::lit( '"a"' ),
				'right' => self::lit( '"a"' ),
			);
		}

		if ( in_array( $definition->id(), array( 'in', 'not_in' ), true ) ) {
			return array(
				'left'  => self::lit( '1' ),
				'right' => self::lit( '[2]' ),
			);
		}

		return array(
			'left'  => self::lit( '1' ),
			'right' => self::lit( '2' ),
		);
	}
}
