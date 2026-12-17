<?php
/**
 * Operand compatibility tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Validation;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Engine\Validation\OperandCompatibility;
use WPVibes\WebhookCraft\Engine\Validation\StaticType;
use WPVibes\WebhookCraft\Engine\Validation\TypeCompatibility;

/**
 * Distinguishes statically impossible operand combinations (NEVER) from values that need a
 * runtime check (RUNTIME) and those that always fit (ALWAYS).
 */
final class OperandCompatibilityTest extends TestCase {

	/**
	 * Equality over strings and integers.
	 */
	private static function equals(): OperatorDefinition {
		$types = array( ValueType::STRING, ValueType::INTEGER, ValueType::NULL );

		return new OperatorDefinition( 'equals', 'Equals', $types, OperandRelation::SAME_TYPE, $types );
	}

	/**
	 * List membership.
	 */
	private static function in(): OperatorDefinition {
		return new OperatorDefinition( 'in', 'Is one of', array( ValueType::STRING, ValueType::INTEGER ), OperandRelation::ELEMENT_OF, array( ValueType::LIST ) );
	}

	public function test_same_type_classification(): void {
		$string   = StaticType::of( ValueType::STRING );
		$integer  = StaticType::of( ValueType::INTEGER );
		$nullable = $string->with( ValueType::NULL );

		self::assertSame( TypeCompatibility::ALWAYS, OperandCompatibility::check( self::equals(), $string, $string )['relation'] );
		self::assertSame( TypeCompatibility::NEVER, OperandCompatibility::check( self::equals(), $string, $integer )['relation'] );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( self::equals(), $nullable, $string )['relation'], 'Nullable values are runtime-checked.' );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( self::equals(), new StaticType( array( ValueType::STRING, ValueType::INTEGER ) ), $integer )['relation'], 'Polymorphic values are runtime-checked.' );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( self::equals(), null, $integer )['relation'], 'Unknown types are never static errors.' );
	}

	public function test_each_side_is_checked_against_its_own_types(): void {
		$result = OperandCompatibility::check( self::equals(), StaticType::of( ValueType::DECIMAL ), StaticType::of( ValueType::BOOLEAN ) );

		self::assertSame( TypeCompatibility::NEVER, $result['left'] );
		self::assertSame( TypeCompatibility::NEVER, $result['right'] );

		$partial = OperandCompatibility::check( self::equals(), new StaticType( array( ValueType::STRING, ValueType::DECIMAL ) ), StaticType::of( ValueType::STRING ) );
		self::assertSame( TypeCompatibility::RUNTIME, $partial['left'] );
	}

	public function test_membership_uses_the_right_list_element_types(): void {
		$string = StaticType::of( ValueType::STRING );

		self::assertSame( TypeCompatibility::ALWAYS, OperandCompatibility::check( self::in(), $string, new StaticType( array( ValueType::LIST ), null, array( ValueType::STRING ) ) )['relation'] );
		self::assertSame( TypeCompatibility::NEVER, OperandCompatibility::check( self::in(), $string, new StaticType( array( ValueType::LIST ), null, array( ValueType::INTEGER ) ) )['relation'] );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( self::in(), $string, new StaticType( array( ValueType::LIST ), null, array( ValueType::INTEGER, ValueType::STRING ) ) )['relation'] );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( self::in(), $string, StaticType::of( ValueType::LIST ) )['relation'], 'Unknown elements are runtime-checked.' );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( self::in(), $string, new StaticType( array( ValueType::LIST ), null, array() ) )['relation'], 'An empty literal list is not a type error.' );
		self::assertSame( TypeCompatibility::NEVER, OperandCompatibility::check( self::in(), $string, $string )['right'], 'The right operand must be a list.' );
	}

	public function test_unary_operators_ignore_the_right_side(): void {
		$exists = new OperatorDefinition( 'exists', 'Exists', array( ValueType::STRING ), OperandRelation::NONE );
		$result = OperandCompatibility::check( $exists, StaticType::of( ValueType::STRING ), null );

		self::assertSame( TypeCompatibility::ALWAYS, $result['left'] );
		self::assertSame( TypeCompatibility::ALWAYS, $result['relation'] );
	}

	public function test_relations_use_only_types_each_side_accepts(): void {
		$ordered = array( ValueType::INTEGER, ValueType::DECIMAL, ValueType::DATETIME );
		$gte     = new OperatorDefinition( 'gte', 'At least', $ordered, OperandRelation::SAME_TYPE, $ordered );

		$nullable_date = new StaticType( array( ValueType::DATETIME, ValueType::NULL ) );
		$nullable_sum  = new StaticType( array( ValueType::DECIMAL, ValueType::NULL ) );

		self::assertSame( TypeCompatibility::NEVER, OperandCompatibility::check( $gte, $nullable_date, $nullable_sum )['relation'], 'Null is shared but not accepted.' );
		self::assertSame( TypeCompatibility::ALWAYS, OperandCompatibility::check( $gte, $nullable_date, StaticType::of( ValueType::DATETIME ) )['relation'] );
		self::assertSame( TypeCompatibility::RUNTIME, OperandCompatibility::check( $gte, StaticType::of( ValueType::NULL ), $nullable_sum )['relation'], 'A side with no accepted type is reported on that side only.' );

		$in = new OperatorDefinition( 'in', 'Is one of', array( ValueType::STRING ), OperandRelation::ELEMENT_OF, array( ValueType::LIST ) );
		self::assertSame( TypeCompatibility::NEVER, OperandCompatibility::check( $in, new StaticType( array( ValueType::INTEGER, ValueType::STRING ) ), new StaticType( array( ValueType::LIST ), null, array( ValueType::INTEGER ) ) )['relation'], 'The shared element type must be accepted on the left.' );
	}

	public function test_union_merges_list_elements_and_keeps_only_guaranteed_schemas(): void {
		$coupons = new StaticType( array( ValueType::LIST ), null, array( ValueType::STRING ) );

		self::assertSame( array( ValueType::STRING, ValueType::INTEGER ), $coupons->union( new StaticType( array( ValueType::LIST ), null, array( ValueType::INTEGER ) ) )->element_types() );
		self::assertSame( array( ValueType::STRING ), $coupons->union( new StaticType( array( ValueType::LIST ), null, array() ) )->element_types(), 'An empty default adds nothing.' );
		self::assertNull( $coupons->union( StaticType::of( ValueType::LIST ) )->element_types(), 'Unknown elements stay unknown.' );
		self::assertSame( array( ValueType::STRING ), $coupons->union( StaticType::of( ValueType::STRING ) )->element_types(), 'A scalar default adds no elements.' );
		self::assertSame( array( ValueType::LIST, ValueType::STRING ), $coupons->union( StaticType::of( ValueType::STRING ) )->types() );

		$schema = array( new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD ) );
		$items  = new StaticType( array( ValueType::LIST ), $schema );

		self::assertSame( $schema, $items->union( new StaticType( array( ValueType::LIST ), null, array() ) )->item_schema() );
		self::assertSame( $schema, $items->union( new StaticType( array( ValueType::LIST ), $schema ) )->item_schema() );
		self::assertNull( $items->union( new StaticType( array( ValueType::LIST ), null, array( ValueType::OBJECT ) ) )->item_schema(), 'Fallback objects do not guarantee the schema.' );
	}

	public function test_static_type_classification(): void {
		self::assertSame( TypeCompatibility::ALWAYS, StaticType::classify( array( ValueType::STRING ), array( ValueType::STRING, ValueType::NULL ) ) );
		self::assertSame( TypeCompatibility::RUNTIME, StaticType::classify( array( ValueType::STRING, ValueType::NULL ), array( ValueType::STRING ) ) );
		self::assertSame( TypeCompatibility::NEVER, StaticType::classify( array( ValueType::NULL ), array( ValueType::STRING ) ) );
		self::assertSame( TypeCompatibility::NEVER, StaticType::classify( array(), array( ValueType::STRING ) ) );
	}
}
