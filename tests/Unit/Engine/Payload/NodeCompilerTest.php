<?php
/**
 * Node compiler tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Payload;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use stdClass;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationTrace;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Payload\CompilationResult;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Covers node evaluation (ARCHITECTURE.md §7.2, §17.1 compiler, ADR-0014): exact literals and
 * containers, missing-value policies, map and filter scopes, the shared budget and collection
 * limit, safe templates, exact decimals, condition operands (decision D7) and determinism.
 *
 * Every payload is a complete flow that passes the validator, compiled against the pilot
 * catalog with the real core transformers and operators.
 */
final class NodeCompilerTest extends TestCase {

	/**
	 * The pilot flow with another payload.
	 *
	 * @param stdClass $payload Payload node.
	 */
	private static function flow( stdClass $payload ): stdClass {
		$flow = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ), false, 512, JSON_THROW_ON_ERROR );
		self::assertInstanceOf( stdClass::class, $flow );

		$flow->payload = $payload;

		return $flow;
	}

	/**
	 * Compiles a flow against the synthetic order.
	 *
	 * @param stdClass                 $flow      Flow.
	 * @param array<string, DataValue> $overrides Replacement field values.
	 * @param EvaluationTrace|null     $trace     Trace collector.
	 */
	private static function compile( stdClass $flow, array $overrides = array(), ?EvaluationTrace $trace = null ): CompilationResult {
		$json       = json_encode( $flow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		$definition = StrictJsonDecoder::for_configuration()->decode( $json );
		$context    = EvaluationContext::create( new FixedClock(), 'en_IN', new DateTimeZone( 'Asia/Kolkata' ), $trace );

		return ( new FlowCompiler( PilotCatalog::runtime( $overrides )->catalog ) )->compile( $definition, new ResolutionContext( PilotCatalog::order_event() ), $context );
	}

	/**
	 * The compact JSON body of a payload.
	 *
	 * @param stdClass                 $payload   Payload node.
	 * @param array<string, DataValue> $overrides Replacement field values.
	 */
	private static function body( stdClass $payload, array $overrides = array() ): string {
		return JsonSerializer::for_payloads()->serialize( self::compile( self::flow( $payload ), $overrides )->payload() );
	}

	/**
	 * The `code@pointer` of a failing compilation.
	 *
	 * @param stdClass                 $flow      Flow.
	 * @param array<string, DataValue> $overrides Replacement field values.
	 */
	private static function failure( stdClass $flow, array $overrides = array() ): string {
		try {
			self::compile( $flow, $overrides );
		} catch ( EvaluationException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( 'The compilation did not fail.' );
	}

	/**
	 * A node.
	 *
	 * @param string               $kind    Kind.
	 * @param array<string, mixed> $members Members.
	 */
	private static function node( string $kind, array $members = array() ): stdClass {
		return (object) array_merge( array( 'kind' => $kind ), $members );
	}

	/**
	 * A field node.
	 *
	 * @param string               $ref   Reference.
	 * @param array<string, mixed> $extra Further members.
	 */
	private static function field( string $ref, array $extra = array() ): stdClass {
		return self::node( 'field', array_merge( array( 'ref' => $ref ), $extra ) );
	}

	/**
	 * A literal node.
	 *
	 * @param mixed $value Value.
	 */
	private static function literal( mixed $value ): stdClass {
		return self::node( 'literal', array( 'value' => $value ) );
	}

	/**
	 * An object node.
	 *
	 * @param array<string, stdClass> $entries Values by key, in order.
	 */
	private static function object( array $entries ): stdClass {
		$list = array();
		foreach ( $entries as $key => $value ) {
			$list[] = (object) array(
				'key'   => (string) $key,
				'value' => $value,
			);
		}

		return self::node( 'object', array( 'entries' => $list ) );
	}

	/**
	 * A condition group with one rule.
	 *
	 * @param stdClass      $left     Left operand.
	 * @param string        $operator Operator.
	 * @param stdClass|null $right    Right operand.
	 */
	private static function rule_group( stdClass $left, string $operator, ?stdClass $right = null ): stdClass {
		$rule = array(
			'kind'     => 'rule',
			'left'     => $left,
			'operator' => $operator,
		);
		if ( null !== $right ) {
			$rule['right'] = $right;
		}

		return (object) array(
			'kind'     => 'group',
			'mode'     => 'all',
			'children' => array( (object) $rule ),
		);
	}

	public function test_literals_keep_exact_types_and_shapes(): void {
		$value = json_decode( '{"0":[],"1042":{},"empty":"","f":false,"z":0,"n":null,"nested":{"a":[1,"x",true]}}', false, 512, JSON_THROW_ON_ERROR );

		self::assertSame( '{"0":[],"1042":{},"empty":"","f":false,"z":0,"n":null,"nested":{"a":[1,"x",true]}}', self::body( self::literal( $value ) ) );
		self::assertSame( '"{{order.number}}"', self::body( self::literal( '{{order.number}}' ) ), 'Literals are never interpolated.' );
	}

	public function test_object_and_array_nodes_keep_order_and_empty_containers(): void {
		$payload = self::object(
			array(
				'z' => self::node( 'array', array( 'items' => array() ) ),
				'a' => self::node( 'object', array( 'entries' => array() ) ),
				'm' => self::node( 'array', array( 'items' => array( self::literal( 1 ), self::field( 'order.paid_at' ), self::literal( false ) ) ) ),
			)
		);

		self::assertSame( '{"z":[],"a":{},"m":[1,null,false]}', self::body( $payload ), 'Entry order, {} and [], explicit null and false are kept.' );
	}

	public function test_missing_value_policies_apply_per_node(): void {
		$payload = self::object(
			array(
				'omitted'   => self::field( 'order.shipping.phone', array( 'on_missing' => 'omit' ) ),
				'nulled'    => self::field( 'order.shipping.phone', array( 'on_missing' => 'null' ) ),
				'defaulted' => self::field(
					'order.shipping.phone',
					array(
						'on_missing'    => 'default',
						'default_value' => 'n/a',
					)
				),
				'present'   => self::field( 'order.number', array( 'on_missing' => 'omit' ) ),
			)
		);

		self::assertSame( '{"nulled":null,"defaulted":"n/a","present":"1042"}', self::body( $payload ), 'Only the missing entry is omitted.' );

		$error = self::object( array( 'phone' => self::field( 'order.shipping.phone' ) ) );
		self::assertSame( 'webhook_craft_value_missing@/payload/entries/0/value', self::failure( self::flow( $error ) ), 'The flow default is error.' );

		$explicit = self::object( array( 'phone' => self::field( 'order.shipping.phone', array( 'on_missing' => 'error' ) ) ) );
		self::assertSame( 'webhook_craft_value_missing@/payload/entries/0/value', self::failure( self::flow( $explicit ) ) );

		self::assertSame( 'webhook_craft_value_missing@/payload', self::failure( self::flow( self::field( 'order.shipping.phone' ) ) ), 'The root node too.' );
	}

	public function test_the_flow_wide_policy_is_the_default_for_nodes_without_their_own(): void {
		$flow = self::flow(
			self::object(
				array(
					'inherited' => self::field( 'order.shipping.phone' ),
					'own'       => self::field(
						'order.shipping.phone',
						array(
							'on_missing'    => 'default',
							'default_value' => 0,
						)
					),
				)
			)
		);

		$flow->delivery->missing_value_policy = 'null';

		self::assertSame( '{"inherited":null,"own":0}', JsonSerializer::for_payloads()->serialize( self::compile( $flow )->payload() ) );
	}

	public function test_array_items_never_shift(): void {
		$payload = self::node(
			'array',
			array(
				'items' => array(
					self::literal( 'first' ),
					self::field( 'order.shipping.phone', array( 'on_missing' => 'null' ) ),
					self::literal( 'third' ),
				),
			)
		);

		self::assertSame( '["first",null,"third"]', self::body( $payload ) );
	}

	public function test_a_missing_aware_transform_resolves_missing_before_the_policy(): void {
		$payload = self::field(
			'order.shipping.phone',
			array(
				'transforms' => array(
					(object) array(
						'id'      => 'text.trim',
						'options' => new stdClass(),
					),
					(object) array(
						'id'      => 'text.default',
						'options' => (object) array( 'value' => 'none' ),
					),
				),
			)
		);

		self::assertSame( '"none"', self::body( $payload ), 'text.trim is skipped; text.default replaces missing; the error policy never applies.' );
	}

	public function test_map_and_filter_use_scoped_item_and_index(): void {
		$expensive = self::node(
			'filter',
			array(
				'source'    => self::field( 'order.items' ),
				'condition' => self::rule_group( self::field( 'item.quantity' ), 'gte', self::literal( 2 ) ),
			)
		);

		$payload = self::node(
			'map',
			array(
				'source' => $expensive,
				'body'   => self::node( 'template', array( 'template' => '{{index}}:{{item.name}} ({{order.number}})' ) ),
			)
		);

		self::assertSame( '["0:Ker Sangri Pickle (1042)"]', self::body( $payload ), 'A filter keeps order and the element schema; root fields stay available.' );

		$letters = self::node(
			'map',
			array(
				'source' => self::literal( array( 'a', 'b' ) ),
				'body'   => self::node( 'template', array( 'template' => '{{index}}={{item}}' ) ),
			)
		);

		self::assertSame( '["0=a","1=b"]', self::body( $letters ), 'The bare item of a literal list.' );

		$empty = self::node(
			'map',
			array(
				'source' => self::field( 'order.coupons' ),
				'body'   => self::field( 'item' ),
			)
		);

		self::assertSame( '[]', self::body( $empty ), 'An empty list is valid.' );
	}

	public function test_nested_maps_use_the_innermost_scope(): void {
		$payload = self::node(
			'map',
			array(
				'source' => self::literal( array( 'x', 'y' ) ),
				'body'   => self::node(
					'map',
					array(
						'source' => self::field( 'order.items' ),
						'body'   => self::node( 'template', array( 'template' => '{{index}}{{item.sku}}' ) ),
					)
				),
			)
		);

		$overrides = array(
			'order.items' => DataValue::list_of(
				array(
					DataValue::object_of(
						array(
							'name' => DataValue::string( 'A' ),
							'sku'  => DataValue::string( 'S1' ),
						)
					),
				)
			),
		);

		self::assertSame( '[["0S1"],["0S1"]]', self::body( $payload, $overrides ) );
	}

	public function test_collections_are_limited_to_500_elements(): void {
		$payload = self::node(
			'map',
			array(
				'source' => self::field( 'order.coupons' ),
				'body'   => self::field( 'index' ),
			)
		);

		$coupons = static fn ( int $count ): array => array( 'order.coupons' => DataValue::list_of( array_fill( 0, $count, DataValue::string( 'C' ) ) ) );

		self::assertStringEndsWith( ',499]', self::body( $payload, $coupons( 500 ) ) );
		self::assertSame( 'webhook_craft_collection_too_large@/payload', self::failure( self::flow( $payload ), $coupons( 501 ) ) );
	}

	public function test_nested_iteration_shares_the_operation_budget(): void {
		$inner = self::node(
			'map',
			array(
				'source' => self::literal( range( 1, 60 ) ),
				'body'   => self::field( 'index' ),
			)
		);

		$within = self::node(
			'map',
			array(
				'source' => self::literal( range( 1, 30 ) ),
				'body'   => $inner,
			)
		);

		self::assertStringStartsWith( '[[0,1,', self::body( $within ), '30 × 60 element bodies fit in 5,000 operations.' );

		$beyond = self::node(
			'map',
			array(
				'source' => self::literal( range( 1, 100 ) ),
				'body'   => $inner,
			)
		);

		self::assertStringStartsWith( 'webhook_craft_operation_budget_exceeded@/payload/body', self::failure( self::flow( $beyond ) ), '100 × 60 do not: the budget is shared.' );
	}

	public function test_templates_are_inserted_as_json_text(): void {
		$payload = self::node( 'template', array( 'template' => "He said \"hi\"\n\\{{literal}} {{order.number}} \\ }}" ) );

		self::assertSame( '"He said \"hi\"\n{{literal}} 1042 \\\\ }}"', self::body( $payload ), 'Quotes, newlines, escaped braces and backslashes stay text.' );

		$quoted = array( 'order.number' => DataValue::string( '"}{{order.status}}' ) );
		self::assertSame( '"No. \"}{{order.status}}"', self::body( self::node( 'template', array( 'template' => 'No. {{order.number}}' ) ), $quoted ), 'Values are never parsed again.' );
	}

	public function test_decimals_stay_exact(): void {
		$payload = self::object(
			array(
				'total'  => self::field( 'order.total' ),
				'amount' => self::field(
					'order.total',
					array(
						'transforms' => array(
							(object) array(
								'id'      => 'number.to_json_number',
								'options' => new stdClass(),
							),
						),
					)
				),
			)
		);

		self::assertSame( '{"total":"849.00","amount":849.00}', self::body( $payload ), 'A decimal string by default; an exact number token only when asked.' );
	}

	public function test_missing_condition_operands_make_rules_false(): void {
		$flow = self::flow( self::literal( 'sent' ) );

		$flow->conditions = self::rule_group( self::field( 'order.shipping.phone' ), 'exists' );
		self::assertFalse( self::compile( $flow )->matched, 'Decision D7: the flow-wide error policy does not apply to operands.' );

		$flow->conditions = self::rule_group( self::field( 'order.shipping.phone' ), 'not_equals', self::literal( 'x' ) );
		self::assertFalse( self::compile( $flow )->matched, 'Missing never counts as unequal.' );

		$flow->conditions = self::rule_group( self::field( 'order.paid_at' ), 'exists' );
		self::assertTrue( self::compile( $flow )->matched, 'Null exists.' );

		$flow->conditions = self::rule_group( self::field( 'order.shipping.phone', array( 'on_missing' => 'null' ) ), 'is_null' );
		self::assertTrue( self::compile( $flow )->matched, 'An operand may set its own policy.' );

		$flow->conditions = self::rule_group( self::field( 'order.shipping.phone', array( 'on_missing' => 'error' ) ), 'exists' );
		self::assertSame( 'webhook_craft_value_missing@/conditions/children/0/left', self::failure( $flow ) );
	}

	public function test_filter_conditions_follow_the_same_operand_rules(): void {
		$payload = self::node(
			'map',
			array(
				'source' => self::node(
					'filter',
					array(
						'source'    => self::field( 'order.items' ),
						'condition' => self::rule_group( self::field( 'item.sku' ), 'exists' ),
					)
				),
				'body'   => self::field( 'item.name' ),
			)
		);

		$overrides = array(
			'order.items' => DataValue::list_of(
				array(
					DataValue::object_of( array( 'name' => DataValue::string( 'No SKU' ) ) ),
					DataValue::object_of(
						array(
							'name' => DataValue::string( 'Null SKU' ),
							'sku'  => DataValue::null(),
						)
					),
				)
			),
		);

		self::assertSame( '["Null SKU"]', self::body( $payload, $overrides ) );
	}

	public function test_output_is_deterministic_for_frozen_inputs(): void {
		$flow = self::flow(
			self::node(
				'map',
				array(
					'source' => self::field( 'order.items' ),
					'body'   => self::node( 'template', array( 'template' => '{{index}} {{item.name}} {{order.created_at}}' ) ),
				)
			)
		);

		$first  = new EvaluationTrace();
		$second = new EvaluationTrace();

		self::assertSame(
			JsonSerializer::for_payloads()->serialize( self::compile( $flow, array(), $first )->payload() ),
			JsonSerializer::for_payloads()->serialize( self::compile( $flow, array(), $second )->payload() )
		);
		self::assertSame( $first->entries(), $second->entries() );
	}
}
