<?php
/**
 * Definition and stable ID tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Registry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\DefinitionGuard;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Domain\Registry\StableId;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;

/**
 * Covers stable ID grammar and definition validation.
 */
final class DefinitionTest extends TestCase {

	/**
	 * Namespaced ID cases.
	 *
	 * @return iterable<string, array{string, bool}>
	 */
	public static function namespaced_ids(): iterable {
		yield 'trigger' => array( 'wc.order.submitted', true );
		yield 'transformer' => array( 'phone.normalize', true );
		yield 'underscore' => array( 'number.minor_units', true );
		yield 'single segment' => array( 'equals', false );
		yield 'uppercase' => array( 'Text.trim', false );
		yield 'empty segment' => array( 'text..trim', false );
		yield 'leading digit' => array( '1text.trim', false );
		yield 'hyphen' => array( 'text.strip-html', false );
		yield 'call syntax' => array( 'text.trim()', false );
		yield 'too long' => array( 'a.' . str_repeat( 'b', 99 ), false );
		yield 'trailing newline' => array( "text.trim\n", false );
	}

	#[DataProvider( 'namespaced_ids' )]
	public function test_namespaced_id_grammar( string $id, bool $valid ): void {
		self::assertSame( $valid, StableId::is_namespaced( $id ) );
	}

	public function test_simple_id_grammar(): void {
		self::assertTrue( StableId::is_simple( 'not_equals' ) );
		self::assertFalse( StableId::is_simple( 'text.trim' ) );
		self::assertFalse( StableId::is_simple( '' ) );
		self::assertFalse( StableId::is_simple( "equals\n" ), 'A trailing newline must not pass the anchor.' );
	}

	public function test_provider_rejects_fields_outside_its_namespace(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_field_outside_provider' ) );
		new ProviderDefinition(
			'order',
			'Order',
			array( new FieldDefinition( 'post.title', 'Title', ValueType::STRING, false, Sensitivity::STANDARD ) )
		);
	}

	public function test_provider_rejects_duplicate_fields(): void {
		$field = new FieldDefinition( 'order.number', 'Order number', ValueType::STRING, false, Sensitivity::STANDARD );

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_duplicate_field_id' ) );
		new ProviderDefinition( 'order', 'Order', array( $field, $field ) );
	}

	public function test_item_schema_only_on_lists(): void {
		$item = new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD );

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_item_schema_requires_list' ) );
		new FieldDefinition( 'order.items', 'Items', ValueType::OBJECT, false, Sensitivity::STANDARD, '', array( $item ) );
	}

	public function test_order_items_catalog_projection(): void {
		$items = new FieldDefinition(
			'order.items',
			'Line items',
			ValueType::LIST,
			false,
			Sensitivity::STANDARD,
			'Stored line item facts at order time.',
			array(
				new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD ),
				new FieldDefinition( 'quantity', 'Quantity', ValueType::INTEGER, false, Sensitivity::STANDARD ),
				new FieldDefinition( 'sku', 'SKU', ValueType::STRING, true, Sensitivity::STANDARD ),
			)
		);

		$phone = new FieldDefinition( 'order.billing.phone', 'Billing phone', ValueType::STRING, true, Sensitivity::PERSONAL );

		$provider = new ProviderDefinition( 'order', 'Order', array( $items, $phone ) );
		$data     = $provider->to_array();

		self::assertSame( 'array', $data['fields'][0]['type'] );
		self::assertSame( 'quantity', $data['fields'][0]['item_schema'][1]['id'] );
		self::assertTrue( $data['fields'][0]['item_schema'][2]['nullable'] );
		self::assertSame( 'personal', $data['fields'][1]['sensitivity'] );
	}

	public function test_trigger_definition_validates_providers_and_source(): void {
		$trigger = new TriggerDefinition( 'wp.post.published', 'Post published', 'Non-publish to publish transition.', 'wordpress', array( 'event', 'site', 'post' ) );
		self::assertSame( array( 'event', 'site', 'post' ), $trigger->provider_ids() );

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_invalid_provider_list' ) );
		new TriggerDefinition( 'wp.post.published', 'Post published', '', 'wordpress', array( 'post', 'post' ) );
	}

	public function test_transformer_requires_types(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_invalid_type_list' ) );
		new TransformerDefinition( 'text.trim', 'Trim', '', 'text', array(), array( ValueType::STRING ) );
	}

	public function test_operator_ids_are_single_segment(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_invalid_stable_id' ) );
		new OperatorDefinition( 'cond.equals', 'Equals', array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
	}

	public function test_labels_must_not_be_blank(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_invalid_label' ) );
		new OperatorDefinition( 'equals', '   ', array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
	}

	public function test_label_length_counts_code_points_without_mbstring(): void {
		$limit = DefinitionGuard::MAX_LABEL_CHARACTERS;

		// 191 two-byte characters (382 bytes) are within the limit.
		$operator = new OperatorDefinition( 'equals', str_repeat( 'é', $limit ), array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
		self::assertSame( str_repeat( 'é', $limit ), $operator->to_array()['label'] );

		// Four-byte characters count once each.
		new OperatorDefinition( 'equals', str_repeat( '😀', $limit ), array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_invalid_label' ) );
		new OperatorDefinition( 'equals', str_repeat( 'é', $limit + 1 ), array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
	}

	public function test_labels_must_be_valid_utf8(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_invalid_label' ) );
		new OperatorDefinition( 'equals', "Equals \xC3\x28", array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
	}

	public function test_operator_contracts_describe_both_operands(): void {
		$in = new OperatorDefinition( 'in', 'Is one of', array( ValueType::STRING, ValueType::INTEGER ), OperandRelation::ELEMENT_OF, array( ValueType::LIST ) );

		self::assertTrue( $in->requires_right() );
		self::assertSame( OperandRelation::ELEMENT_OF, $in->relation() );
		self::assertSame( array( ValueType::LIST ), $in->right_types() );
		self::assertSame(
			array(
				'id'          => 'in',
				'label'       => 'Is one of',
				'left_types'  => array( 'string', 'integer' ),
				'relation'    => 'element_of',
				'right_types' => array( 'array' ),
				'version'     => 1,
			),
			$in->to_array()
		);

		$exists = new OperatorDefinition( 'exists', 'Exists', array( ValueType::STRING ), OperandRelation::NONE );
		self::assertFalse( $exists->requires_right() );
		self::assertSame( array(), $exists->right_types() );
	}

	public function test_item_schemas_are_copied_by_value(): void {
		$email  = new FieldDefinition( 'email', 'Email', ValueType::STRING, false, Sensitivity::STANDARD );
		$schema = array( &$email );
		$list   = new FieldDefinition( 'order.contacts', 'Contacts', ValueType::LIST, false, Sensitivity::STANDARD, '', $schema );

		$email = new FieldDefinition( 'email', 'Email', ValueType::STRING, false, Sensitivity::PERSONAL );

		$item_schema = $list->item_schema();
		self::assertNotNull( $item_schema );
		self::assertSame( Sensitivity::STANDARD, $item_schema[0]->sensitivity(), 'The stored schema keeps the checked entry.' );
		self::assertSame( Sensitivity::STANDARD, $list->contained_sensitivity(), 'Sensitivity matches the stored schema.' );

		$inner  = new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD );
		$nested = array( &$inner );
		$rows   = new FieldDefinition( 'rows', 'Rows', ValueType::LIST, false, Sensitivity::STANDARD, '', $nested );
		$outer  = new FieldDefinition( 'order.groups', 'Groups', ValueType::LIST, false, Sensitivity::STANDARD, '', array( $rows ) );

		$inner = new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::PERSONAL );

		self::assertSame( Sensitivity::STANDARD, $outer->contained_sensitivity(), 'Nested schemas stay consistent.' );

		$empty = new FieldDefinition( 'order.empty', 'Empty', ValueType::LIST, false, Sensitivity::STANDARD, '', array() );
		self::assertSame( array(), $empty->item_schema(), 'An empty schema stays empty, not null.' );
		self::assertNull( ( new FieldDefinition( 'order.plain', 'Plain', ValueType::LIST, false, Sensitivity::STANDARD ) )->item_schema() );
	}

	public function test_item_field_ids_must_be_addressable_as_scoped_references(): void {
		$fits = new FieldDefinition( str_repeat( 'a', FieldDefinition::MAX_ITEM_FIELD_ID_LENGTH ), 'Fits', ValueType::STRING, false, Sensitivity::STANDARD );
		$list = new FieldDefinition( 'order.rows', 'Rows', ValueType::LIST, false, Sensitivity::STANDARD, '', array( $fits ) );
		self::assertNotNull( $list->item_schema() );

		$too_long = new FieldDefinition( str_repeat( 'a', FieldDefinition::MAX_ITEM_FIELD_ID_LENGTH + 1 ), 'Too long', ValueType::STRING, false, Sensitivity::STANDARD );

		$this->expectException( RegistryException::class );
		new FieldDefinition( 'order.rows', 'Rows', ValueType::LIST, false, Sensitivity::STANDARD, '', array( $too_long ) );
	}

	/**
	 * Inconsistent operator contracts.
	 *
	 * @return iterable<string, array{OperandRelation, list<ValueType>}>
	 */
	public static function inconsistent_operator_contracts(): iterable {
		yield 'unary with right types' => array( OperandRelation::NONE, array( ValueType::STRING ) );
		yield 'binary without right types' => array( OperandRelation::SAME_TYPE, array() );
		yield 'membership in a non-list' => array( OperandRelation::ELEMENT_OF, array( ValueType::STRING ) );
		yield 'membership with extra right types' => array( OperandRelation::ELEMENT_OF, array( ValueType::LIST, ValueType::STRING ) );
		yield 'same type with no type both sides accept' => array( OperandRelation::SAME_TYPE, array( ValueType::INTEGER ) );
	}

	/**
	 * Covers inconsistent operator contracts.
	 *
	 * @param OperandRelation $relation    Relation.
	 * @param array           $right_types Right types.
	 *
	 * @phpstan-param list<ValueType> $right_types
	 */
	#[DataProvider( 'inconsistent_operator_contracts' )]
	public function test_rejects_inconsistent_operator_contracts( OperandRelation $relation, array $right_types ): void {
		$this->expectException( RegistryException::class );
		new OperatorDefinition( 'op', 'Operator', array( ValueType::STRING ), $relation, $right_types );
	}

	public function test_list_fields_declare_their_element_type(): void {
		$codes = new FieldDefinition( 'order.coupons', 'Coupons', ValueType::LIST, false, Sensitivity::STANDARD, '', null, ValueType::STRING );
		self::assertSame( ValueType::STRING, $codes->item_type() );
		self::assertSame( 'string', $codes->to_array()['item_type'] );

		$items = new FieldDefinition(
			'order.items',
			'Items',
			ValueType::LIST,
			false,
			Sensitivity::STANDARD,
			'',
			array( new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD ) )
		);
		self::assertSame( ValueType::OBJECT, $items->item_type(), 'An item schema implies object elements.' );

		$untyped = new FieldDefinition( 'order.notes', 'Notes', ValueType::LIST, false, Sensitivity::STANDARD );
		self::assertNull( $untyped->item_type() );
	}

	/**
	 * Invalid element type declarations.
	 *
	 * @return iterable<string, array{ValueType, ValueType, bool}>
	 */
	public static function invalid_item_types(): iterable {
		yield 'element type on a scalar field' => array( ValueType::STRING, ValueType::STRING, false );
		yield 'null element type' => array( ValueType::LIST, ValueType::NULL, false );
		yield 'scalar element type with an item schema' => array( ValueType::LIST, ValueType::STRING, true );
	}

	/**
	 * Covers invalid element type declarations.
	 *
	 * @param ValueType $type        Field type.
	 * @param ValueType $item_type   Element type.
	 * @param bool      $with_schema Whether to declare an item schema too.
	 */
	#[DataProvider( 'invalid_item_types' )]
	public function test_rejects_invalid_item_types( ValueType $type, ValueType $item_type, bool $with_schema ): void {
		$schema = $with_schema ? array( new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD ) ) : null;

		$this->expectException( RegistryException::class );
		new FieldDefinition( 'order.field', 'Field', $type, false, Sensitivity::STANDARD, '', $schema, $item_type );
	}
}
