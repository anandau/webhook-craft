<?php
/**
 * Flow validator tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Validation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\OptionSchema;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Validation\ValidationResult;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionCount;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionFirst;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberToJsonNumber;
use WPVibes\WebhookCraft\Engine\Validation\FlowValidator;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;
use WPVibes\WebhookCraft\Tests\Support\StubTransformer;

/**
 * Covers structural and semantic validation of complete flow definitions (ADR-0012).
 */
final class FlowValidatorTest extends TestCase {

	/**
	 * The canonical pilot flow as stdClass objects (so {} and [] stay distinct).
	 */
	private static function pilot_flow(): stdClass {
		$flow = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ), false, 512, JSON_THROW_ON_ERROR );
		self::assertInstanceOf( stdClass::class, $flow );

		return $flow;
	}

	/**
	 * Validates a (mutated) flow.
	 *
	 * @param stdClass          $flow    Flow.
	 * @param PilotCatalog|null $catalog Catalog.
	 */
	private static function validate( stdClass $flow, ?PilotCatalog $catalog = null ): ValidationResult {
		$json = json_encode( $flow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );

		return ( new FlowValidator( ( $catalog ?? new PilotCatalog() )->catalog ) )->validate_json( $json );
	}

	/**
	 * A literal node.
	 *
	 * @param mixed $value Value.
	 */
	private static function literal( mixed $value ): stdClass {
		return (object) array(
			'kind'  => 'literal',
			'value' => $value,
		);
	}

	/**
	 * A field node.
	 *
	 * @param string $ref Reference.
	 */
	private static function field( string $ref ): stdClass {
		return (object) array(
			'kind' => 'field',
			'ref'  => $ref,
		);
	}

	/**
	 * A rule.
	 *
	 * @param stdClass      $left     Left operand.
	 * @param string        $operator Operator.
	 * @param stdClass|null $right    Right operand.
	 */
	private static function rule( stdClass $left, string $operator, ?stdClass $right = null ): stdClass {
		$rule = (object) array(
			'kind'     => 'rule',
			'left'     => $left,
			'operator' => $operator,
		);

		if ( null !== $right ) {
			$rule->right = $right;
		}

		return $rule;
	}

	/**
	 * A group.
	 *
	 * @param array  $children Children.
	 * @param string $mode     Mode.
	 *
	 * @phpstan-param list<stdClass> $children
	 */
	private static function group( array $children, string $mode = 'all' ): stdClass {
		return (object) array(
			'kind'     => 'group',
			'mode'     => $mode,
			'children' => $children,
		);
	}

	public function test_accepts_the_canonical_pilot_flow(): void {
		$result = self::validate( self::pilot_flow() );

		self::assertSame( array(), $result->to_array() );
		self::assertTrue( $result->is_valid() );
	}

	public function test_accepts_unconditional_flows_and_valid_variations(): void {
		$flow             = self::pilot_flow();
		$flow->conditions = null;

		// Omit on an object entry, default with a default value, index inside a map, filter with item scope.
		$flow->payload->entries[0]->value->on_missing    = 'omit';
		$flow->payload->entries[3]->value->on_missing    = 'default';
		$flow->payload->entries[3]->value->default_value = '0.00';

		$flow->payload->entries[5]->value->body->entries[] = (object) array(
			'key'   => 'position',
			'value' => self::field( 'index' ),
		);

		$flow->payload->entries[] = (object) array(
			'key'   => 'skus',
			'value' => (object) array(
				'kind'      => 'filter',
				'source'    => self::field( 'order.items' ),
				'condition' => self::group( array( self::rule( self::field( 'item.sku' ), 'exists' ) ) ),
			),
		);

		$flow->payload->entries[] = (object) array(
			'key'   => 'nested',
			'value' => self::literal( json_decode( '{"0":[],"1042":{},"constructor_name":null,"":false}', false ) ),
		);

		$flow->destination->query[] = (object) array(
			'key'   => 'order',
			'value' => self::field( 'order.number' ),
		);

		// Bare item over a typed scalar list, in a field and a template; nested scopes.
		$flow->payload->entries[] = (object) array(
			'key'   => 'coupons',
			'value' => (object) array(
				'kind'   => 'map',
				'source' => self::field( 'order.coupons' ),
				'body'   => (object) array(
					'kind'     => 'template',
					'template' => '{{index}}:{{item}} for {{order.number}}',
				),
			),
		);

		$flow->payload->entries[5]->value->body->entries[] = (object) array(
			'key'   => 'codes',
			'value' => (object) array(
				'kind'   => 'map',
				'source' => self::field( 'order.coupons' ),
				'body'   => self::field( 'item' ),
			),
		);

		$flow->payload->entries[5]->value->body->entries[] = (object) array(
			'key'   => 'line',
			'value' => self::field( 'item' ),
		);

		// Operand contracts: list membership, nullable equality (runtime-checked), ordered comparison.
		$flow->conditions = self::group(
			array(
				self::rule( self::field( 'order.status' ), 'in', self::literal( array( 'processing', 'completed' ) ) ),
				self::rule( self::field( 'order.status' ), 'not_in', self::field( 'order.coupons' ) ),
				self::rule( self::field( 'order.paid_at' ), 'equals', self::literal( null ) ),
				self::rule( self::field( 'order.customer_id' ), 'gte', self::literal( 0 ) ),
				self::rule( self::field( 'order.status' ), 'in', self::literal( array() ) ),
			)
		);

		self::assertSame( array(), self::validate( $flow )->to_array() );
	}

	public function test_a_known_but_unavailable_trigger_is_refused_with_its_own_code(): void {
		$flow    = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ), false, 512, JSON_THROW_ON_ERROR );
		$catalog = new PilotCatalog( true, array(), array(), null, false, false, array( 'wc.order.submitted' => 'webhook_craft_woocommerce_missing' ) );
		$codes   = array_map( static fn ( $error ): string => $error->code . '@' . $error->pointer, self::validate( $flow, $catalog )->errors() );

		self::assertContains( 'webhook_craft_trigger_unavailable@/trigger/id', $codes, 'Not unknown: the order integration is inactive (ADR-0025).' );
		self::assertNotContains( 'webhook_craft_unknown_trigger@/trigger/id', $codes );
	}

	/**
	 * Invalid flows: mutation, expected code, expected pointer.
	 *
	 * @return iterable<string, array{\Closure, string, string}>
	 */
	public static function invalid_flows(): iterable {
		yield 'unknown trigger' => array(
			static function ( stdClass $flow ): void {
				$flow->trigger->id = 'wc.order.unknown';
			},
			'webhook_craft_unknown_trigger',
			'/trigger/id',
		);
		yield 'trigger option not in schema' => array(
			static function ( stdClass $flow ): void {
				$flow->trigger->options = (object) array( 'post_type' => 'post' );
			},
			'webhook_craft_option_unknown',
			'/trigger/options/post_type',
		);
		yield 'option key not a simple ID' => array(
			static function ( stdClass $flow ): void {
				$flow->trigger->options = (object) array( 'Bad-Key' => 1 );
			},
			'webhook_craft_invalid_option_key',
			'/trigger/options/Bad-Key',
		);
		yield 'unsupported schema version' => array(
			static function ( stdClass $flow ): void {
				$flow->schema_version = 2;
			},
			'webhook_craft_unsupported_schema_version',
			'/schema_version',
		);
		yield 'unknown root member' => array(
			static function ( stdClass $flow ): void {
				$flow->notes = 'x';
			},
			'webhook_craft_unknown_member',
			'/notes',
		);
		yield 'missing delivery' => array(
			static function ( stdClass $flow ): void {
				unset( $flow->delivery );
			},
			'webhook_craft_required_member',
			'/delivery',
		);
		yield 'unknown transformer' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[1]->value->transforms[0]->id = 'text.unknown';
			},
			'webhook_craft_unknown_transformer',
			'/payload/entries/1/value/transforms/0/id',
		);
		yield 'transformer option schema violation' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[2]->value->transforms[0]->options->region = 'IND';
			},
			'webhook_craft_option_out_of_range',
			'/payload/entries/2/value/transforms/0/options/region',
		);
		yield 'transformer required option missing' => array(
			static function ( stdClass $flow ): void {
				unset( $flow->payload->entries[2]->value->transforms[0]->options->region );
			},
			'webhook_craft_option_required',
			'/payload/entries/2/value/transforms/0/options/region',
		);
		yield 'transform type mismatch' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->transforms = array(
					(object) array(
						'id'      => 'text.trim',
						'options' => new stdClass(),
					),
				);
			},
			'webhook_craft_transform_type_mismatch',
			'/payload/entries/5/value/transforms/0',
		);
		yield 'transform chain type flows through outputs' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[6]->value->transforms[] = (object) array(
					'id'      => 'collection.join',
					'options' => new stdClass(),
				);
			},
			'webhook_craft_transform_type_mismatch',
			'/payload/entries/6/value/transforms/1',
		);
		yield 'too many transforms' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[1]->value->transforms = array_fill(
					0,
					13,
					(object) array(
						'id'      => 'text.trim',
						'options' => new stdClass(),
					)
				);
			},
			'webhook_craft_too_many_transforms',
			'/payload/entries/1/value/transforms',
		);
		yield 'duplicate object key' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[1]->key = 'order_number';
			},
			'webhook_craft_duplicate_key',
			'/payload/entries/1/key',
		);
		yield 'reserved object key' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[1]->key = 'constructor';
			},
			'webhook_craft_reserved_key',
			'/payload/entries/1/key',
		);
		yield 'empty object key' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[1]->key = '';
			},
			'webhook_craft_invalid_key',
			'/payload/entries/1/key',
		);
		yield 'reserved key nested in a literal' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value = self::literal( json_decode( '{"a":[{"__proto__":{"x":1}}]}', false ) );
			},
			'webhook_craft_reserved_key',
			'/payload/entries/0/value/value/a/0/__proto__',
		);
		yield 'reserved key nested in a default value' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->on_missing    = 'default';
				$flow->payload->entries[0]->value->default_value = json_decode( '{"prototype":1}', false );
			},
			'webhook_craft_reserved_key',
			'/payload/entries/0/value/default_value/prototype',
		);
		yield 'reserved key nested in options' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[1]->value->transforms[1]->options->value = json_decode( '{"constructor":1}', false );
			},
			'webhook_craft_reserved_key',
			'/payload/entries/1/value/transforms/1/options/value/constructor',
		);
		yield 'unknown field' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->ref = 'order.nonexistent';
			},
			'webhook_craft_unknown_field',
			'/payload/entries/0/value/ref',
		);
		yield 'field outside the trigger providers' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->ref = 'post.title';
			},
			'webhook_craft_field_not_available_for_trigger',
			'/payload/entries/0/value/ref',
		);
		yield 'malformed reference' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->ref = 'order.items[0]';
			},
			'webhook_craft_invalid_reference',
			'/payload/entries/0/value/ref',
		);
		yield 'item reference outside map' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->ref = 'item.name';
			},
			'webhook_craft_reference_out_of_scope',
			'/payload/entries/0/value/ref',
		);
		yield 'index outside map' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->ref = 'index';
			},
			'webhook_craft_reference_out_of_scope',
			'/payload/entries/0/value/ref',
		);
		yield 'undeclared item field' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->body->entries[0]->value->ref = 'item.colour';
			},
			'webhook_craft_unknown_item_field',
			'/payload/entries/5/value/body/entries/0/value/ref',
		);
		yield 'item fields unknown after a transformed source' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->source->transforms = array(
					(object) array(
						'id'      => 'text.default',
						'options' => (object) array( 'value' => array() ),
					),
				);
			},
			'webhook_craft_item_schema_unknown',
			'/payload/entries/5/value/body/entries/0/value/ref',
		);
		yield 'map source is not a list' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->source = self::field( 'order.number' );
			},
			'webhook_craft_collection_source_not_list',
			'/payload/entries/5/value/source',
		);
		yield 'unclosed template token' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[6]->value->body->template = '{{item.name × {{item.quantity}}';
			},
			'webhook_craft_template_invalid_reference',
			'/payload/entries/6/value/body/template',
		);
		yield 'template without closing braces' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[6]->value->body->template = 'x {{item.name';
			},
			'webhook_craft_template_unclosed_token',
			'/payload/entries/6/value/body/template',
		);
		yield 'template references a list' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[6]->value->body->template = '{{order.items}}';
			},
			'webhook_craft_template_reference_not_scalar',
			'/payload/entries/6/value/body/template',
		);
		yield 'template references an item outside scope' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value = (object) array(
					'kind'     => 'template',
					'template' => 'Order {{item.name}}',
				);
			},
			'webhook_craft_reference_out_of_scope',
			'/payload/entries/0/value/template',
		);
		yield 'empty top-level condition group' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions = self::group( array() );
			},
			'webhook_craft_empty_condition_group',
			'/conditions/children',
		);
		yield 'empty nested condition group' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[] = self::group( array(), 'any' );
			},
			'webhook_craft_empty_condition_group',
			'/conditions/children/1/children',
		);
		yield 'unknown operator' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0]->operator = 'matches_regex';
			},
			'webhook_craft_unknown_operator',
			'/conditions/children/0/operator',
		);
		yield 'binary operator without right operand' => array(
			static function ( stdClass $flow ): void {
				unset( $flow->conditions->children[0]->right );
			},
			'webhook_craft_operator_requires_right',
			'/conditions/children/0',
		);
		yield 'unary operator with right operand' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0]->operator = 'exists';
			},
			'webhook_craft_operator_takes_no_right',
			'/conditions/children/0/right',
		);
		yield 'operand type mismatch' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0]->left = self::field( 'order.items' );
			},
			'webhook_craft_operand_type_mismatch',
			'/conditions/children/0/left',
		);
		yield 'map inside a condition operand' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0]->left = (object) array(
					'kind'   => 'map',
					'source' => self::field( 'order.items' ),
					'body'   => self::field( 'item.name' ),
				);
			},
			'webhook_craft_collection_node_in_condition',
			'/conditions/children/0/left',
		);
		yield 'condition nesting deeper than 5' => array(
			static function ( stdClass $flow ): void {
				$group = self::group( array( self::rule( self::field( 'order.status' ), 'exists' ) ) );
				for ( $level = 0; $level < 5; $level++ ) {
					$group = self::group( array( $group ) );
				}
				$flow->conditions = $group;
			},
			'webhook_craft_condition_too_deep',
			'/conditions/children/0/children/0/children/0/children/0/children/0',
		);
		yield 'more than 50 children in a group' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions = self::group( array_fill( 0, 51, self::rule( self::field( 'order.status' ), 'exists' ) ) );
			},
			'webhook_craft_too_many_condition_children',
			'/conditions/children',
		);
		yield 'more than 50 rules in the flow' => array(
			static function ( stdClass $flow ): void {
				$rules            = array_fill( 0, 26, self::rule( self::field( 'order.status' ), 'exists' ) );
				$flow->conditions = self::group( array( self::group( $rules ), self::group( $rules ) ) );
			},
			'webhook_craft_too_many_condition_rules',
			'',
		);
		yield 'empty filter condition' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value = (object) array(
					'kind'      => 'filter',
					'source'    => self::field( 'order.items' ),
					'condition' => self::group( array() ),
				);
			},
			'webhook_craft_empty_condition_group',
			'/payload/entries/5/value/condition/children',
		);
		yield 'node deeper than 12' => array(
			static function ( stdClass $flow ): void {
				$node = self::literal( 1 );
				for ( $level = 0; $level < 12; $level++ ) {
					$node = (object) array(
						'kind'  => 'array',
						'items' => array( $node ),
					);
				}
				$flow->payload = $node;
			},
			'webhook_craft_node_too_deep',
			'/payload' . str_repeat( '/items/0', 12 ),
		);
		yield 'more than 256 nodes' => array(
			static function ( stdClass $flow ): void {
				$flow->payload = (object) array(
					'kind'  => 'array',
					'items' => array_fill( 0, 256, self::literal( 1 ) ),
				);
			},
			'webhook_craft_too_many_nodes',
			'',
		);
		yield 'omit outside an object entry' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->body->entries[0]->value = (object) array(
					'kind'       => 'array',
					'items'      => array( self::field( 'item.name' ) ),
					'on_missing' => 'null',
				);

				$flow->payload->entries[5]->value->body->entries[0]->value->items[0]->on_missing = 'omit';
			},
			'webhook_craft_omit_outside_object_entry',
			'/payload/entries/5/value/body/entries/0/value/items/0/on_missing',
		);
		yield 'default policy without value' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->on_missing = 'default';
			},
			'webhook_craft_required_member',
			'/payload/entries/0/value/default_value',
		);
		yield 'default value without default policy' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->default_value = 'x';
			},
			'webhook_craft_default_value_without_default_policy',
			'/payload/entries/0/value/default_value',
		);
		yield 'unknown missing policy' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->on_missing = 'skip';
			},
			'webhook_craft_invalid_value',
			'/payload/entries/0/value/on_missing',
		);
		yield 'unknown node kind' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value = (object) array(
					'kind' => 'expression',
					'code' => '1+1',
				);
			},
			'webhook_craft_unknown_node_kind',
			'/payload/entries/0/value/kind',
		);
		yield 'unknown node member' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->eval = 'x';
			},
			'webhook_craft_unknown_member',
			'/payload/entries/0/value/eval',
		);
		yield 'literal without value' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value = (object) array( 'kind' => 'literal' );
			},
			'webhook_craft_required_member',
			'/payload/entries/0/value/value',
		);
		yield 'non-HTTPS destination' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->url = 'http://example.com/webhook';
			},
			'webhook_craft_invalid_url',
			'/destination/url',
		);
		yield 'destination URL with fragment' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->url = 'https://example.com/webhook#x';
			},
			'webhook_craft_invalid_url',
			'/destination/url',
		);
		yield 'GET with a body' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->method = 'GET';
			},
			'webhook_craft_get_with_body',
			'/destination/body_format',
		);
		yield 'header value with CR/LF' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->headers = array(
					(object) array(
						'name'  => 'X-Test',
						'value' => "a\r\nInjected: 1",
					),
				);
			},
			'webhook_craft_invalid_header_value',
			'/destination/headers/0/value',
		);
		yield 'invalid header name' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->headers = array(
					(object) array(
						'name'  => 'Bad Header',
						'value' => 'a',
					),
				);
			},
			'webhook_craft_invalid_header_name',
			'/destination/headers/0/name',
		);
		yield 'too many headers' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->headers = array_fill(
					0,
					65,
					(object) array(
						'name'  => 'X-A',
						'value' => 'a',
					)
				);
			},
			'webhook_craft_too_many_headers',
			'/destination/headers',
		);
		yield 'inline secret in authentication' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->authentication = (object) array(
					'type'  => 'bearer',
					'token' => 'not-a-real-secret',
				);
			},
			'webhook_craft_unknown_member',
			'/destination/authentication/token',
		);
		yield 'unknown authentication type' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->authentication = (object) array( 'type' => 'oauth2' );
			},
			'webhook_craft_invalid_value',
			'/destination/authentication/type',
		);
		yield 'timeout above maximum' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->timeout_seconds = 31;
			},
			'webhook_craft_out_of_range',
			'/destination/timeout_seconds',
		);
		yield 'query value references an unknown field' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->query = array(
					(object) array(
						'key'   => 'id',
						'value' => self::field( 'order.nonexistent' ),
					),
				);
			},
			'webhook_craft_unknown_field',
			'/destination/query/0/value/ref',
		);
		yield 'attempts above maximum' => array(
			static function ( stdClass $flow ): void {
				$flow->delivery->max_attempts = 9;
			},
			'webhook_craft_out_of_range',
			'/delivery/max_attempts',
		);
		yield 'flow-wide omit policy' => array(
			static function ( stdClass $flow ): void {
				$flow->delivery->missing_value_policy = 'omit';
			},
			'webhook_craft_invalid_value',
			'/delivery/missing_value_policy',
		);
		yield 'invalid idempotency header' => array(
			static function ( stdClass $flow ): void {
				$flow->delivery->receiver_idempotency = (object) array( 'header' => "Idempotency-Key\r\n" );
			},
			'webhook_craft_invalid_header_name',
			'/delivery/receiver_idempotency/header',
		);
		yield 'right operand of the wrong type' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0] = self::rule( self::field( 'order.status' ), 'in', self::literal( 5 ) );
			},
			'webhook_craft_operand_type_mismatch',
			'/conditions/children/0/right',
		);
		yield 'same-type operands that can never match' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0]->right = self::literal( 5 );
			},
			'webhook_craft_operands_incompatible',
			'/conditions/children/0',
		);
		yield 'membership in a literal list of another type' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0] = self::rule( self::field( 'order.status' ), 'in', self::literal( array( 1, 2 ) ) );
			},
			'webhook_craft_operands_incompatible',
			'/conditions/children/0',
		);
		yield 'membership in a typed list field of another type' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0] = self::rule( self::field( 'order.id' ), 'not_in', self::field( 'order.coupons' ) );
			},
			'webhook_craft_operands_incompatible',
			'/conditions/children/0',
		);
		yield 'ordered comparison of a string' => array(
			static function ( stdClass $flow ): void {
				$flow->conditions->children[0] = self::rule( self::field( 'order.status' ), 'gte', self::literal( 'a' ) );
			},
			'webhook_craft_operand_type_mismatch',
			'/conditions/children/0/left',
		);
		yield 'bare item outside a collection' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[0]->value->ref = 'item';
			},
			'webhook_craft_reference_out_of_scope',
			'/payload/entries/0/value/ref',
		);
		yield 'bare item over a list with undeclared elements' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->source = self::field( 'order.notes' );
				$flow->payload->entries[5]->value->body   = self::field( 'item' );
			},
			'webhook_craft_item_type_unknown',
			'/payload/entries/5/value/body/ref',
		);
		yield 'item field over a scalar list' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[5]->value->source = self::field( 'order.coupons' );
			},
			'webhook_craft_item_not_object',
			'/payload/entries/5/value/body/entries/0/value/ref',
		);
		yield 'bare item of objects in a template' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries[6]->value->body->template = 'Item {{item}}';
			},
			'webhook_craft_template_reference_not_scalar',
			'/payload/entries/6/value/body/template',
		);
		yield 'URL over the byte limit within the character limit' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->url = 'https://example.com/' . str_repeat( 'é', 1100 );
			},
			'webhook_craft_invalid_url',
			'/destination/url',
		);
		yield 'header value over the byte limit within the character limit' => array(
			static function ( stdClass $flow ): void {
				$flow->destination->headers = array(
					(object) array(
						'name'  => 'X-Note',
						'value' => str_repeat( 'é', 1100 ),
					),
				);
			},
			'webhook_craft_invalid_header_value',
			'/destination/headers/0/value',
		);
		yield 'wrong JSON type' => array(
			static function ( stdClass $flow ): void {
				$flow->payload->entries = new stdClass();
			},
			'webhook_craft_invalid_type',
			'/payload/entries',
		);
	}

	/**
	 * Covers each invalid flow.
	 *
	 * @param \Closure $mutate  Mutation.
	 * @param string   $code    Expected code.
	 * @param string   $pointer Expected pointer.
	 */
	#[DataProvider( 'invalid_flows' )]
	public function test_rejects_invalid_flows( \Closure $mutate, string $code, string $pointer ): void {
		$flow = self::pilot_flow();
		$mutate( $flow );

		$result = self::validate( $flow );

		self::assertFalse( $result->is_valid() );
		self::assertTrue( $result->has( $code, $pointer ), 'Got: ' . (string) json_encode( $result->to_array() ) );
	}

	public function test_transformer_validate_options_codes_are_reported(): void {
		$rejecting = new StubTransformer(
			new TransformerDefinition(
				'text.reject',
				'Reject',
				'Rejects every option set.',
				'text',
				array( ValueType::STRING ),
				array( ValueType::STRING )
			),
			'webhook_craft_custom_option_rule'
		);

		$leaky = new StubTransformer(
			new TransformerDefinition( 'text.leaky', 'Leaky', '', 'text', array( ValueType::STRING ), array( ValueType::STRING ) ),
			'Value 9876543210 is not allowed'
		);

		$catalog = new PilotCatalog( true, array(), array( $rejecting, $leaky ) );

		$flow = self::pilot_flow();

		$flow->payload->entries[0]->value->transforms = array(
			(object) array(
				'id'      => 'text.reject',
				'options' => new stdClass(),
			),
			(object) array(
				'id'      => 'text.leaky',
				'options' => new stdClass(),
			),
		);

		$result = self::validate( $flow, $catalog );

		self::assertTrue( $result->has( 'webhook_craft_custom_option_rule', '/payload/entries/0/value/transforms/0/options' ) );
		self::assertTrue( $result->has( 'webhook_craft_invalid_transform_options', '/payload/entries/0/value/transforms/1/options' ), 'Non-code messages never leak.' );
	}

	public function test_invalid_options_never_reach_the_callback_even_after_error_overflow(): void {
		$counting = new StubTransformer(
			new TransformerDefinition(
				'text.counting',
				'Counting',
				'Counts option validation calls.',
				'text',
				array( ValueType::STRING ),
				array( ValueType::STRING ),
				array(
					'type'       => 'object',
					'properties' => array( 'region' => array( 'type' => 'string' ) ),
					'required'   => array( 'region' ),
				)
			)
		);

		$catalog = new PilotCatalog( true, array(), array( $counting ) );

		$flow = self::pilot_flow();

		$flow->payload->entries[0]->value->transforms = array(
			(object) array(
				'id'      => 'text.counting',
				'options' => new stdClass(),
			),
		);

		self::assertFalse( self::validate( $flow, $catalog )->is_valid() );
		self::assertSame( 0, $counting->calls, 'Without other errors.' );

		for ( $index = 0; $index < 51; $index++ ) {
			$flow->{'unknown_' . $index} = 1;
		}

		$result = self::validate( $flow, $catalog );

		self::assertCount( 51, $result->errors() );
		self::assertSame( 'webhook_craft_too_many_errors', $result->errors()[50]->code );
		self::assertSame( 0, $counting->calls, 'After the stored errors overflow.' );
	}

	public function test_a_throwing_options_callback_becomes_a_safe_code(): void {
		$broken = new StubTransformer(
			new TransformerDefinition( 'text.broken', 'Broken', '', 'text', array( ValueType::STRING ), array( ValueType::STRING ) ),
			null,
			true
		);

		$flow = self::pilot_flow();

		$flow->payload->entries[0]->value->transforms = array(
			(object) array(
				'id'      => 'text.broken',
				'options' => new stdClass(),
			),
		);

		$result = self::validate( $flow, new PilotCatalog( true, array(), array( $broken ) ) );

		self::assertSame( 1, $broken->calls );
		self::assertTrue( $result->has( 'webhook_craft_invalid_transform_options', '/payload/entries/0/value/transforms/0/options' ) );
		self::assertStringNotContainsString( '9876543210', (string) json_encode( $result->to_array() ) );
	}

	public function test_option_errors_stop_at_the_remaining_budget(): void {
		$listing = new StubTransformer(
			new TransformerDefinition(
				'text.listing',
				'Listing',
				'Takes a list of objects.',
				'text',
				array( ValueType::STRING ),
				array( ValueType::STRING ),
				array(
					'type'       => 'object',
					'properties' => array(
						'rows' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'a' => array( 'type' => 'string' ),
									'b' => array( 'type' => 'string' ),
								),
								'required'   => array( 'a', 'b' ),
							),
						),
					),
				)
			)
		);

		$flow = self::pilot_flow();

		$flow->payload->entries[0]->value->transforms = array(
			(object) array(
				'id'      => 'text.listing',
				'options' => (object) array( 'rows' => array_fill( 0, 100, new stdClass() ) ),
			),
		);

		$first  = self::validate( $flow, new PilotCatalog( true, array(), array( $listing ) ) );
		$second = self::validate( $flow, new PilotCatalog( true, array(), array( $listing ) ) );

		self::assertCount( 51, $first->errors() );
		self::assertSame( 'webhook_craft_too_many_errors', $first->errors()[50]->code );
		self::assertSame( '/payload/entries/0/value/transforms/0/options/rows/0/a', $first->errors()[0]->pointer );
		self::assertSame( '/payload/entries/0/value/transforms/0/options/rows/0/b', $first->errors()[1]->pointer );
		self::assertSame( $first->to_array(), $second->to_array(), 'Ordering is deterministic.' );
		self::assertSame( 0, $listing->calls );
	}

	public function test_option_schema_collection_is_bounded(): void {
		$rows = array(
			'type'       => 'object',
			'properties' => array(
				'rows' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'a' => array( 'type' => 'string' ),
							'b' => array( 'type' => 'string' ),
						),
						'required'   => array( 'a', 'b' ),
					),
				),
			),
		);

		$value = DataValue::object_of( array( 'rows' => DataValue::list_of( array_fill( 0, 100, DataValue::object_of( array() ) ) ) ) );

		self::assertCount( 200, OptionSchema::validate( $rows, $value, Path::root() ) );
		self::assertCount( 7, OptionSchema::validate( $rows, $value, Path::root(), 7 ) );
		self::assertCount( 1, OptionSchema::validate( $rows, $value, Path::root(), 0 ), 'At least one error is always reported.' );
		self::assertSame( array(), OptionSchema::validate( array( 'type' => 'object' ), DataValue::object_of( array() ), Path::root(), 1 ) );
	}

	public function test_destination_urls_match_the_schema_parity_fixture(): void {
		$fixture = json_decode( PilotCatalog::fixture( 'tests/Fixtures/schema-parity/destination-urls.json' ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $fixture );

		foreach ( array( 'accepted', 'rejected' ) as $group ) {
			self::assertIsArray( $fixture[ $group ] );
			foreach ( $fixture[ $group ] as $url ) {
				self::assertIsString( $url );

				$flow = self::pilot_flow();

				$flow->destination->url = $url;

				$result = self::validate( $flow );
				$label  = $group . ' ' . bin2hex( $url );

				if ( 'accepted' === $group ) {
					self::assertTrue( $result->is_valid(), $label );
				} else {
					self::assertTrue( $result->has( 'webhook_craft_invalid_url', '/destination/url' ), $label );
				}
			}
		}
	}

	public function test_null_alone_never_makes_a_transform_compatible(): void {
		$string_or_null = self::stub( 'text.string_or_null', array( ValueType::STRING, ValueType::NULL ), array( ValueType::STRING ) );
		$string_only    = self::stub( 'text.string_only', array( ValueType::STRING ), array( ValueType::STRING ) );
		$date_or_null   = self::stub( 'text.date_or_null', array( ValueType::STRING ), array( ValueType::DATETIME, ValueType::NULL ) );
		$mixed_output   = self::stub( 'text.mixed_output', array( ValueType::STRING ), array( ValueType::STRING, ValueType::INTEGER, ValueType::NULL ) );
		$catalog        = new PilotCatalog( true, array(), array( $string_or_null, $string_only, $date_or_null, $mixed_output ) );

		$check = static function ( stdClass $node, string ...$transforms ) use ( $catalog ): ValidationResult {
			$node->transforms = array_map(
				static fn ( string $id ): stdClass => (object) array(
					'id'      => $id,
					'options' => new stdClass(),
				),
				$transforms
			);

			$flow = self::pilot_flow();

			$flow->payload = $node;

			return self::validate( $flow, $catalog );
		};

		$mismatch = 'webhook_craft_transform_type_mismatch';

		self::assertTrue( $check( self::field( 'order.paid_at' ), 'text.string_or_null' )->has( $mismatch, '/payload/transforms/0' ), 'A nullable date only shares null with string-or-null.' );
		self::assertTrue( $check( self::field( 'order.shipping.phone' ), 'text.string_or_null' )->is_valid(), 'A nullable string matches.' );
		self::assertTrue( $check( self::field( 'order.shipping.phone' ), 'text.string_only' )->is_valid(), 'Null in a nullable string is a runtime check.' );
		self::assertTrue( $check( self::literal( null ), 'text.string_only' )->has( $mismatch, '/payload/transforms/0' ), 'Null-only input needs explicit null support.' );
		self::assertTrue( $check( self::literal( null ), 'text.string_or_null' )->is_valid(), 'Null-only input with null support.' );
		self::assertTrue( $check( self::literal( 'x' ), 'text.date_or_null', 'text.string_or_null' )->has( $mismatch, '/payload/transforms/1' ), 'A date-or-null output only shares null.' );
		self::assertTrue( $check( self::literal( 'x' ), 'text.mixed_output', 'text.string_only' )->is_valid(), 'A mixed output that may be a string.' );
	}

	/**
	 * A stub transformer for type checks.
	 *
	 * @param string $id       ID.
	 * @param array  $accepted Accepted input types.
	 * @param array  $output   Output types.
	 *
	 * @phpstan-param list<ValueType> $accepted
	 * @phpstan-param list<ValueType> $output
	 */
	private static function stub( string $id, array $accepted, array $output ): StubTransformer {
		return new StubTransformer( new TransformerDefinition( $id, 'Stub', '', 'text', $accepted, $output ) );
	}

	public function test_the_flow_wide_missing_policy_is_inherited_by_payload_nodes_not_operands(): void {
		$incompatible = 'webhook_craft_operands_incompatible';

		// A map body is a payload node: it inherits the flow-wide policy, so under `null` its
		// possibly missing `item.name` may become null, and the filter may compare it with null.
		$names = static function ( string $flow_policy ): ValidationResult {
			$flow = self::pilot_flow();

			$flow->delivery->missing_value_policy = $flow_policy;
			$flow->payload                        = (object) array(
				'kind'      => 'filter',
				'source'    => (object) array(
					'kind'   => 'map',
					'source' => self::field( 'order.items' ),
					'body'   => self::field( 'item.name' ),
				),
				'condition' => self::group( array( self::rule( self::field( 'item' ), 'equals', self::literal( null ) ) ) ),
			);

			return self::validate( $flow );
		};

		self::assertSame( array(), $names( 'null' )->to_array(), 'Inherited null policy on a payload node.' );
		self::assertTrue( $names( 'error' )->has( $incompatible, '/payload/condition/children/0' ), 'Inherited error policy: the names are never null.' );

		$check = static function ( string $flow_policy, ?string $node_policy ): ValidationResult {
			$number = self::field( 'order.number' );
			if ( null !== $node_policy ) {
				$number->on_missing = $node_policy;
			}

			$flow = self::pilot_flow();

			$flow->delivery->missing_value_policy = $flow_policy;
			$flow->conditions                     = self::group( array( self::rule( $number, 'equals', self::literal( null ) ) ) );

			return self::validate( $flow );
		};

		self::assertTrue( $check( 'null', null )->has( $incompatible, '/conditions/children/0' ), 'Decision D7: a rule operand does not inherit the flow-wide policy; missing makes the rule false.' );
		self::assertSame( array(), $check( 'error', 'null' )->to_array(), 'The null policy set on the operand itself.' );
		self::assertTrue( $check( 'error', null )->has( $incompatible, '/conditions/children/0' ), 'Inherited error policy: a non-nullable field is never null.' );
		self::assertTrue( $check( 'null', 'error' )->has( $incompatible, '/conditions/children/0' ), 'An explicit node policy overrides the flow-wide one.' );

		$invalid = $check( 'omit', null );
		self::assertTrue( $invalid->has( 'webhook_craft_invalid_value', '/delivery/missing_value_policy' ), 'An invalid flow-wide policy is reported.' );
		self::assertTrue( $invalid->has( $incompatible, '/conditions/children/0' ), 'An invalid flow-wide policy is treated as error.' );
	}

	public function test_fallbacks_never_widen_guaranteed_present_nodes(): void {
		$incompatible = 'webhook_craft_operands_incompatible';

		foreach ( array( 'inherited', 'explicit' ) as $form ) {
			$flow = self::pilot_flow();

			$status = self::field( 'order.status' );
			$five   = self::literal( 5 );
			$abc    = self::literal( 'abc' );
			$ten    = self::literal( 10 );

			if ( 'inherited' === $form ) {
				$flow->delivery->missing_value_policy = 'null';
			} else {
				$status->on_missing = 'null';
				$five->on_missing   = 'null';
				$abc->on_missing    = 'null';
				$ten->on_missing    = 'null';
			}

			$flow->conditions = self::group(
				array(
					self::rule( $status, 'not_equals', $five ),
					self::rule( $abc, 'equals', $ten ),
				)
			);

			$result = self::validate( $flow );

			self::assertTrue( $result->has( $incompatible, '/conditions/children/0' ), $form . ': a string field and the literal 5 share no non-null type.' );
			self::assertTrue( $result->has( $incompatible, '/conditions/children/1' ), $form . ': two literals are never missing.' );
		}

		$flow = self::pilot_flow();

		$flow->delivery->missing_value_policy = 'null';

		$flow->payload = (object) array(
			'kind'   => 'map',
			'source' => (object) array(
				'kind'   => 'map',
				'source' => self::field( 'order.items' ),
				'body'   => (object) array(
					'kind'    => 'object',
					'entries' => array(
						(object) array(
							'key'   => 'name',
							'value' => self::field( 'item.name' ),
						),
					),
				),
			),
			'body'   => (object) array(
				'kind'     => 'template',
				'template' => 'Item {{item}}',
			),
		);

		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_template_reference_not_scalar', '/payload/body/template' ), 'A constructed object stays an object.' );

		$flow->payload->body->template = 'Item {{index}}';
		self::assertTrue( self::validate( $flow )->is_valid(), 'The scoped index is present.' );
	}

	public function test_template_tokens_must_be_able_to_render_a_scalar(): void {
		$validator = new FlowValidator( ( new PilotCatalog() )->catalog );
		$code      = 'webhook_craft_template_reference_not_scalar';

		$cases = array(
			'[null]'       => false,
			'[null,{}]'    => false,
			'[null,[]]'    => false,
			'[{}]'         => false,
			'["str",null]' => true,
		);
		foreach ( $cases as $items => $valid ) {
			$flow = self::pilot_flow();

			$flow->payload = (object) array(
				'kind'   => 'map',
				'source' => self::literal( json_decode( $items, false, 512, JSON_THROW_ON_ERROR ) ),
				'body'   => (object) array(
					'kind'     => 'template',
					'template' => 'Item {{item}}',
				),
			);

			$json = json_encode( $flow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
			foreach ( array( $validator->validate_json( $json ), $validator->validate( StrictJsonDecoder::for_configuration()->decode( $json ) ) ) as $result ) {
				if ( $valid ) {
					self::assertTrue( $result->is_valid(), $items . ': a nullable scalar may render.' );
				} else {
					self::assertTrue( $result->has( $code, '/payload/body/template' ), $items . ': no item can render.' );
				}
			}
		}
	}

	public function test_transforms_that_can_return_missing_keep_the_fallback(): void {
		$incompatible = 'webhook_craft_operands_incompatible';

		$catalog = new PilotCatalog(
			true,
			array(),
			array(
				new StubTransformer( new TransformerDefinition( 'collection.first', 'First', 'Empty list returns missing.', 'collection', array( ValueType::LIST ), ValueType::data_types(), returns_missing: true ) ),
				new StubTransformer( new TransformerDefinition( 'collection.last', 'Last', 'Empty list returns missing.', 'collection', array( ValueType::LIST ), ValueType::data_types(), returns_missing: true ) ),
			)
		);

		// A present literal list, then a step that can return missing, then a pass-through step.
		$chain = static function ( string $first ): stdClass {
			$node             = self::literal( array() );
			$node->transforms = array(
				(object) array(
					'id'      => $first,
					'options' => new stdClass(),
				),
				(object) array(
					'id'      => 'text.trim',
					'options' => new stdClass(),
				),
			);

			return $node;
		};

		foreach ( array( 'collection.first', 'collection.last' ) as $id ) {
			// Operands set their policy explicitly (decision D7); payload nodes infer the same
			// type from an inherited one (see the inheritance test above).
			$flow = self::pilot_flow();
			$left = $chain( $id );

			$left->on_missing = 'null';
			$flow->conditions = self::group( array( self::rule( $left, 'equals', self::literal( null ) ) ) );

			self::assertSame( array(), self::validate( $flow, $catalog )->to_array(), $id . ', null: the chain can be missing, so the fallback adds null.' );

			$flow = self::pilot_flow();
			$left = $chain( $id );

			$left->on_missing    = 'default';
			$left->default_value = 42;

			$flow->conditions = self::group( array( self::rule( $left, 'equals', self::literal( 42 ) ) ) );

			self::assertSame( array(), self::validate( $flow, $catalog )->to_array(), $id . ': the default can replace a missing result.' );

			$flow->conditions = self::group( array( self::rule( $chain( $id ), 'equals', self::literal( null ) ) ) );

			self::assertTrue( self::validate( $flow, $catalog )->has( $incompatible, '/conditions/children/0' ), $id . ': under the error policy a trimmed string is never null.' );
		}

		// A step that accepts missing replaces the possibility with its own.
		$flow   = self::pilot_flow();
		$status = self::field( 'order.status' );

		$status->transforms = array(
			(object) array(
				'id'      => 'text.default',
				'options' => (object) array( 'value' => 'pending' ),
			),
			(object) array(
				'id'      => 'text.trim',
				'options' => new stdClass(),
			),
		);

		$status->on_missing = 'null';
		$flow->conditions   = self::group( array( self::rule( $status, 'equals', self::literal( null ) ) ) );

		self::assertTrue( self::validate( $flow, $catalog )->has( $incompatible, '/conditions/children/0' ), 'After text.default the chain is present, so null is not added.' );
	}

	public function test_templates_are_possibly_missing_only_through_their_references(): void {
		$incompatible = 'webhook_craft_operands_incompatible';

		// The operand sets the null policy itself (decision D7), so null is added exactly when
		// the template can be missing.
		$template = static function ( string $text ): stdClass {
			return (object) array(
				'kind'       => 'template',
				'template'   => $text,
				'on_missing' => 'null',
			);
		};

		$flow = self::pilot_flow();

		$flow->conditions = self::group( array( self::rule( $template( 'A {{order.number}}' ), 'equals', self::literal( null ) ) ) );
		self::assertSame( array(), self::validate( $flow )->to_array(), 'A root field can be missing.' );

		$flow->conditions = self::group( array( self::rule( $template( 'A \\{{order.number}}' ), 'equals', self::literal( null ) ) ) );
		self::assertTrue( self::validate( $flow )->has( $incompatible, '/conditions/children/0' ), 'An escaped token is literal text.' );

		$flow->conditions = null;

		$filtered = static function ( string $text ) use ( $template ): stdClass {
			return (object) array(
				'kind'      => 'filter',
				'source'    => self::field( 'order.items' ),
				'condition' => self::group( array( self::rule( $template( $text ), 'equals', self::literal( null ) ) ) ),
			);
		};

		$flow->payload = $filtered( 'Item {{item.name}}' );
		self::assertSame( array(), self::validate( $flow )->to_array(), 'An item field can be missing.' );

		$flow->payload = $filtered( 'Item {{index}}' );
		self::assertTrue( self::validate( $flow )->has( $incompatible, '/payload/condition/children/0' ), 'The scoped index is always present.' );
	}

	public function test_oversized_templates_stop_before_parsing(): void {
		$flow = self::pilot_flow();

		$flow->delivery->missing_value_policy = 'null';

		$flow->payload = (object) array(
			'kind'   => 'map',
			'source' => self::field( 'order.items' ),
			'body'   => (object) array(
				'kind'     => 'template',
				'template' => str_repeat( 'x{{item}}', 2000 ),
			),
		);

		self::assertSame(
			array(
				array(
					'code'    => 'webhook_craft_template_too_long',
					'pointer' => '/payload/body/template',
				),
			),
			self::validate( $flow )->to_array(),
			'One length diagnostic; the tokens are never parsed.'
		);
	}

	public function test_json_numbers_are_allowed_only_at_the_end_of_payload_nodes(): void {
		$catalog = new PilotCatalog( true, array(), array( new NumberToJsonNumber() ) );
		$step    = static fn ( string $id ): stdClass => (object) array(
			'id'      => $id,
			'options' => new stdClass(),
		);

		$flow = self::pilot_flow();

		$flow->payload->entries[3]->value->transforms = array( $step( 'number.to_json_number' ) );
		self::assertSame( array(), self::validate( $flow, $catalog )->to_array(), 'A payload value may be a JSON number.' );

		$flow->payload->entries[3]->value->transforms = array( $step( 'number.to_json_number' ), $step( 'text.trim' ) );
		self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', '/payload/entries/3/value/transforms/1' ), 'Only as the last step.' );

		$flow = self::pilot_flow();
		$left = self::field( 'order.total' );

		$left->transforms = array( $step( 'number.to_json_number' ) );
		$flow->conditions = self::group( array( self::rule( $left, 'exists' ) ) );
		self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', '/conditions/children/0/left' ), 'Never in a condition.' );

		$flow  = self::pilot_flow();
		$value = self::field( 'order.total' );

		$value->transforms        = array( $step( 'number.to_json_number' ) );
		$flow->destination->query = array(
			(object) array(
				'key'   => 'amount',
				'value' => $value,
			),
		);
		self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', '/destination/query/0/value' ), 'Never in a query parameter.' );
	}

	public function test_json_numbers_stay_final_through_maps_and_containers(): void {
		$catalog = new PilotCatalog( true, array(), array( new NumberToJsonNumber(), new CollectionFirst(), new CollectionCount() ) );
		$step    = static fn ( string $id ): stdClass => (object) array(
			'id'      => $id,
			'options' => new stdClass(),
		);
		$numbers = static function () use ( $step ): stdClass {
			$quantity             = self::field( 'item.quantity' );
			$quantity->transforms = array( $step( 'number.to_json_number' ) );

			return (object) array(
				'kind'   => 'map',
				'source' => self::field( 'order.items' ),
				'body'   => $quantity,
			);
		};
		$at      = '/payload/entries/3/value';

		$flow = self::pilot_flow();

		$flow->payload->entries[3]->value = $numbers();
		self::assertSame( array(), self::validate( $flow, $catalog )->to_array(), 'A payload list of exact numbers is valid.' );

		$flow->payload->entries[3]->value = (object) array(
			'kind'   => 'map',
			'source' => $numbers(),
			'body'   => (object) array(
				'kind'     => 'template',
				'template' => 'Qty {{item}}',
			),
		);
		self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', $at . '/body/template' ), 'A template cannot read a JSON number from a map.' );

		foreach ( array( 'collection.first', 'collection.count' ) as $id ) {
			$flow->payload->entries[3]->value             = $numbers();
			$flow->payload->entries[3]->value->transforms = array( $step( $id ) );
			self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', $at . '/transforms/0' ), $id . ' cannot read a list of JSON numbers.' );
		}

		$flow->payload->entries[3]->value             = (object) array(
			'kind'   => 'map',
			'source' => self::field( 'order.items' ),
			'body'   => $numbers(),
		);
		$flow->payload->entries[3]->value->transforms = array( $step( 'collection.first' ) );
		self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', $at . '/transforms/0' ), 'Nested lists are tracked.' );

		$flow->payload->entries[3]->value = (object) array(
			'kind'      => 'filter',
			'source'    => $numbers(),
			'condition' => self::group( array( self::rule( self::field( 'item' ), 'exists' ) ) ),
		);
		self::assertTrue( self::validate( $flow, $catalog )->has( 'webhook_craft_json_number_not_allowed', $at . '/condition/children/0/left' ), 'A filter condition cannot read one.' );

		$flow->payload->entries[3]->value = (object) array(
			'kind'    => 'object',
			'entries' => array(
				(object) array(
					'key'   => 'quantities',
					'value' => $numbers(),
				),
			),
		);
		self::assertSame( array(), self::validate( $flow, $catalog )->to_array(), 'Objects in the payload may hold them.' );
	}

	public function test_comparisons_use_only_the_types_each_side_accepts(): void {
		$nullable_paid_at = self::field( 'order.paid_at' );
		$nullable_total   = self::field( 'order.total' );

		$nullable_paid_at->on_missing = 'null';
		$nullable_total->on_missing   = 'null';

		$flow = self::pilot_flow();

		// Both operands may be null, so null is genuinely shared; it is not an ordered type.
		$flow->conditions = self::group( array( self::rule( $nullable_paid_at, 'gte', $nullable_total ) ) );

		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_operands_incompatible', '/conditions/children/0' ), 'Their only shared type, null, is not ordered.' );

		$flow->conditions = self::group( array( self::rule( $nullable_paid_at, 'gte', self::field( 'order.created_at' ) ) ) );

		self::assertSame( array(), self::validate( $flow )->to_array(), 'A nullable comparison that shares an allowed type is runtime-checked.' );

		$flow->conditions = self::group( array( self::rule( self::field( 'order.paid_at' ), 'equals', self::literal( null ) ) ) );

		self::assertSame( array(), self::validate( $flow )->to_array(), 'Null is allowed for equality.' );
	}

	public function test_list_defaults_widen_element_types(): void {
		$coupons = self::field( 'order.coupons' );

		$coupons->on_missing    = 'default';
		$coupons->default_value = array( 1 );

		$flow = self::pilot_flow();

		$flow->conditions = self::group( array( self::rule( self::field( 'order.id' ), 'in', $coupons ) ) );

		self::assertSame( array(), self::validate( $flow )->to_array(), 'The default may supply integer elements.' );

		$coupons->default_value = array( 'x' );
		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_operands_incompatible', '/conditions/children/0' ), 'Still string-only.' );

		$coupons->default_value = array();
		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_operands_incompatible', '/conditions/children/0' ), 'An empty default adds no elements.' );

		$items = self::field( 'order.items' );

		$items->on_missing    = 'default';
		$items->default_value = array();

		$flow->conditions = null;

		$flow->payload->entries[0]->value = (object) array(
			'kind'   => 'map',
			'source' => $items,
			'body'   => self::field( 'item.name' ),
		);

		self::assertSame( array(), self::validate( $flow )->to_array(), 'An empty default keeps the declared item schema.' );

		$items->default_value = array( (object) array( 'name' => 1 ) );
		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_item_schema_unknown', '/payload/entries/0/value/body/ref' ), 'Fallback objects do not guarantee the schema.' );

		$items->default_value = array( 'x' );
		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_item_schema_unknown', '/payload/entries/0/value/body/ref' ), 'Mixed fallback elements.' );
	}

	public function test_scoped_references_respect_the_full_length_limit(): void {
		$flow = self::pilot_flow();

		$flow->payload->entries[0]->value = (object) array(
			'kind'   => 'map',
			'source' => self::field( 'order.items' ),
			'body'   => self::field( 'item.' . str_repeat( 'a', 96 ) ),
		);

		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_invalid_reference', '/payload/entries/0/value/body/ref' ), '101 characters.' );

		$flow->payload->entries[0]->value->body = self::field( 'item.' . str_repeat( 'a', 95 ) );
		self::assertTrue( self::validate( $flow )->has( 'webhook_craft_unknown_item_field', '/payload/entries/0/value/body/ref' ), '100 characters parse.' );
	}

	public function test_errors_for_malformed_keys_are_json_encodable(): void {
		$validator = new FlowValidator( ( new PilotCatalog() )->catalog );
		$deep      = DataValue::null();
		for ( $level = 0; $level < 70; $level++ ) {
			$deep = DataValue::list_of( array( $deep ) );
		}

		$many = DataValue::list_of( array_fill( 0, FlowSchema::MAX_JSON_VALUES + 1, DataValue::null() ) );

		$cases = array(
			'malformed key'                  => array( DataValue::object_of( array( "bad\xFF" => DataValue::null() ) ), '' ),
			'nested malformed key'           => array( DataValue::object_of( array( 'payload' => DataValue::object_of( array( "bad\xFF" => DataValue::null() ) ) ) ), '/payload' ),
			'too deep below a malformed key' => array( DataValue::object_of( array( "bad\xFF" => $deep ) ), '' ),
			'too many below a malformed key' => array( DataValue::object_of( array( "bad\xFF" => $many ) ), '' ),
			'malformed string value'         => array( DataValue::object_of( array( 'payload' => DataValue::string( "ok\xC3\x28" ) ) ), '/payload' ),
		);

		foreach ( $cases as $label => $case ) {
			$result = $validator->validate( $case[0] );

			self::assertSame(
				array(
					array(
						'code'    => 'webhook_craft_json_invalid_utf8',
						'pointer' => $case[1],
					),
				),
				$result->to_array(),
				$label
			);
			self::assertIsString( json_encode( $result->to_array(), JSON_THROW_ON_ERROR ), $label );
		}

		$oversized = $validator->validate( DataValue::object_of( array( 'payload' => DataValue::string( str_repeat( 'a', 262144 ) ) ) ) );
		self::assertIsString( json_encode( $oversized->to_array(), JSON_THROW_ON_ERROR ), 'Size failures encode too.' );
	}

	public function test_decoding_errors_are_reported_with_offsets(): void {
		$validator = new FlowValidator( ( new PilotCatalog() )->catalog );

		$duplicate = $validator->validate_json( '{"schema_version":1,"schema_version":1}' );
		self::assertSame(
			array(
				array(
					'code'    => 'webhook_craft_json_duplicate_key',
					'pointer' => '',
					'offset'  => 20,
				),
			),
			$duplicate->to_array()
		);

		$flow = PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' );
		self::assertTrue( $validator->validate_json( str_replace( '"timeout_seconds": 15', '"timeout_seconds": 15.0', $flow ) )->has( 'webhook_craft_json_number_not_integer' ) );
		self::assertTrue( $validator->validate_json( str_replace( '"max_attempts": 5', '"max_attempts": 9007199254740992', $flow ) )->has( 'webhook_craft_json_number_out_of_range' ) );
		self::assertTrue( $validator->validate_json( "\xC3\x28" )->has( 'webhook_craft_json_invalid_utf8' ) );
	}

	public function test_typed_values_outside_configuration_json_are_rejected(): void {
		$validator = new FlowValidator( ( new PilotCatalog() )->catalog );
		$flow      = StrictJsonDecoder::for_configuration()->decode( PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ) );

		$with_literal = static function ( DataValue $value ) use ( $flow ): DataValue {
			$entries = array();
			foreach ( $flow->object_entries() as $entry ) {
				if ( 'payload' === $entry[0] ) {
					$entry[1] = DataValue::object_of(
						array(
							'kind'  => DataValue::string( 'literal' ),
							'value' => $value,
						)
					);
				}
				$entries[] = $entry;
			}

			return DataValue::object_from_entries( $entries );
		};

		self::assertTrue( $validator->validate( $with_literal( DataValue::integer( 9007199254740992 ) ) )->has( 'webhook_craft_json_number_out_of_range', '/payload/value' ) );
		self::assertTrue( $validator->validate( $with_literal( DataValue::decimal( '1.50' ) ) )->has( 'webhook_craft_invalid_json_value', '/payload/value' ) );
		self::assertTrue( $validator->validate( $with_literal( DataValue::integer( 9007199254740991 ) ) )->is_valid() );
	}

	public function test_configuration_size_limit(): void {
		$validator = new FlowValidator( ( new PilotCatalog() )->catalog );
		$huge      = DataValue::object_of( array( 'payload' => DataValue::string( str_repeat( 'a', 262144 ) ) ) );

		self::assertSame(
			array(
				array(
					'code'    => 'webhook_craft_config_too_large',
					'pointer' => '/payload',
				),
			),
			$validator->validate( $huge )->to_array()
		);
	}

	public function test_errors_are_bounded(): void {
		$flow = self::pilot_flow();
		for ( $index = 0; $index < 60; $index++ ) {
			$flow->{'unknown_' . $index} = 1;
		}

		$result = self::validate( $flow );

		self::assertCount( 51, $result->errors() );
		self::assertSame( 'webhook_craft_too_many_errors', $result->errors()[50]->code );
	}

	public function test_errors_never_contain_values(): void {
		$flow = self::pilot_flow();

		$flow->destination->headers = array(
			(object) array(
				'name'  => 'X-Secret',
				'value' => "secret-token-value\r\n",
			),
		);

		$flow->payload->entries[0]->value->ref = 'order.secret_field_value';

		$encoded = (string) json_encode( self::validate( $flow )->to_array() );

		self::assertStringNotContainsString( 'secret-token-value', $encoded );
		self::assertStringContainsString( 'webhook_craft_invalid_header_value', $encoded );
	}

	public function test_validation_is_deterministic(): void {
		$flow                                  = self::pilot_flow();
		$flow->payload->entries[0]->value->ref = 'order.nonexistent';
		$flow->delivery->max_attempts          = 0;

		self::assertSame( self::validate( $flow )->to_array(), self::validate( $flow )->to_array() );
		self::assertSame(
			array( 'webhook_craft_unknown_field', 'webhook_craft_out_of_range' ),
			self::validate( $flow )->codes()
		);
	}

	/**
	 * Validates through both entry points: JSON text, and a DataValue decoded with relaxed
	 * limits (so the configuration limits are applied only by the validator).
	 *
	 * @param string $json JSON text.
	 * @return array{0: ValidationResult, 1: ValidationResult}
	 */
	private static function both_paths( string $json ): array {
		$validator = new FlowValidator( ( new PilotCatalog() )->catalog );
		$relaxed   = new StrictJsonDecoder( 16777216, 1000, 10000000, PHP_INT_MIN, PHP_INT_MAX );

		return array( $validator->validate_json( $json ), $validator->validate( $relaxed->decode( $json ) ) );
	}

	/**
	 * Asserts that both entry points agree on whether a code is reported.
	 *
	 * @param string $json     JSON text.
	 * @param string $code     Code.
	 * @param bool   $expected Whether the code is expected.
	 */
	private static function assert_both_paths( string $json, string $code, bool $expected ): void {
		$results = self::both_paths( $json );

		self::assertSame( $expected, $results[0]->has( $code ), 'JSON text: ' . $code );
		self::assertSame( $expected, $results[1]->has( $code ), 'DataValue: ' . $code );
	}

	/**
	 * The pilot flow with a replaced payload, as compact JSON.
	 *
	 * @param mixed $payload Payload node.
	 */
	private static function with_payload( mixed $payload ): string {
		$flow          = self::pilot_flow();
		$flow->payload = $payload;

		return json_encode( $flow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	}

	public function test_depth_limit_is_the_same_for_both_entry_points(): void {
		// Root (1) > payload (2) > literal value (3) > nested lists down to the limit.
		$nested = static function ( int $levels ): mixed {
			$value = 0;
			for ( $level = 0; $level < $levels; $level++ ) {
				$value = array( $value );
			}

			return $value;
		};

		self::assert_both_paths( self::with_payload( self::literal( $nested( 61 ) ) ), 'webhook_craft_json_too_deep', false );
		self::assert_both_paths( self::with_payload( self::literal( $nested( 62 ) ) ), 'webhook_craft_json_too_deep', true );
	}

	public function test_value_count_limit_is_the_same_for_both_entry_points(): void {
		$base  = StrictJsonDecoder::for_configuration()->decode( self::with_payload( self::literal( array() ) ) );
		$count = self::count_values( $base );

		self::assert_both_paths( self::with_payload( self::literal( array_fill( 0, 20000 - $count, 0 ) ) ), 'webhook_craft_json_too_many_values', false );
		self::assert_both_paths( self::with_payload( self::literal( array_fill( 0, 20001 - $count, 0 ) ) ), 'webhook_craft_json_too_many_values', true );
	}

	public function test_canonical_size_limit_is_the_same_for_both_entry_points(): void {
		$base    = self::with_payload( self::literal( '' ) );
		$padding = 262144 - strlen( $base );

		$exact = self::with_payload( self::literal( str_repeat( 'a', $padding ) ) );
		self::assertSame( 262144, strlen( $exact ) );
		self::assert_both_paths( $exact, 'webhook_craft_config_too_large', false );

		$over = self::with_payload( self::literal( str_repeat( 'a', $padding + 1 ) ) );
		self::assert_both_paths( $over, 'webhook_craft_config_too_large', true );

		// Whitespace does not count: a pretty document above 256 KiB with a small canonical form is accepted.
		$pretty = PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ) . str_repeat( "\n", 300000 );
		self::assertGreaterThan( 262144, strlen( $pretty ) );
		self::assertTrue( ( new FlowValidator( ( new PilotCatalog() )->catalog ) )->validate_json( $pretty )->is_valid() );

		// Raw input above the 1 MiB guard is rejected with the same code before parsing.
		$huge = ( new FlowValidator( ( new PilotCatalog() )->catalog ) )->validate_json( str_repeat( ' ', 1048577 ) );
		self::assertTrue( $huge->has( 'webhook_craft_config_too_large' ) );
	}

	public function test_number_limits_are_the_same_for_both_entry_points(): void {
		self::assert_both_paths( self::with_payload( self::literal( 9007199254740991 ) ), 'webhook_craft_json_number_out_of_range', false );
		self::assert_both_paths( self::with_payload( self::literal( 9007199254740992 ) ), 'webhook_craft_json_number_out_of_range', true );
		self::assert_both_paths( self::with_payload( self::literal( -9007199254740992 ) ), 'webhook_craft_json_number_out_of_range', true );
	}

	/**
	 * Counts values (scalars and containers) in pre-order.
	 *
	 * @param DataValue $value Value.
	 */
	private static function count_values( DataValue $value ): int {
		$count = 1;
		if ( ValueType::LIST === $value->type() ) {
			foreach ( $value->list_items() as $item ) {
				$count += self::count_values( $item );
			}
		} elseif ( ValueType::OBJECT === $value->type() ) {
			foreach ( $value->object_entries() as $entry ) {
				$count += self::count_values( $entry[1] );
			}
		}

		return $count;
	}
}
