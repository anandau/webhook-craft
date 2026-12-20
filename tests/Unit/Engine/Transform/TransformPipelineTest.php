<?php
/**
 * Transform pipeline tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Transform;

use Closure;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TypeError;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationBudget;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Transform\TransformPipeline;
use WPVibes\WebhookCraft\Tests\Support\CoreCatalog;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\ScriptedTransformer;

/**
 * Covers chain mechanics: missing pass-through, runtime type and option checks, output
 * checks, safe error codes, error paths and the shared budget.
 */
final class TransformPipelineTest extends TestCase {

	/**
	 * A scripted transformer.
	 *
	 * @param string  $id              ID.
	 * @param Closure $script          Body.
	 * @param array   $accepted        Accepted types.
	 * @param array   $output          Output types.
	 * @param bool    $returns_missing Whether missing may be returned.
	 *
	 * @phpstan-param Closure(DataValue): DataValue $script
	 * @phpstan-param list<ValueType> $accepted
	 * @phpstan-param list<ValueType> $output
	 */
	private static function scripted( string $id, Closure $script, array $accepted = array( ValueType::STRING ), array $output = array( ValueType::STRING ), bool $returns_missing = false ): ScriptedTransformer {
		return new ScriptedTransformer( new TransformerDefinition( $id, 'Test', '', 'test', $accepted, $output, array( 'type' => 'object' ), false, array(), 1, $returns_missing ), $script );
	}

	/**
	 * Applies a chain.
	 *
	 * @param array                 $extra  Extra transformers.
	 * @param string                $steps  Steps JSON.
	 * @param DataValue             $input  Input.
	 * @param EvaluationBudget|null $budget Budget.
	 *
	 * @phpstan-param list<ScriptedTransformer> $extra
	 */
	private static function apply( array $extra, string $steps, DataValue $input, ?EvaluationBudget $budget = null ): DataValue {
		$context = new EvaluationContext( new FixedClock(), 'en_US', new DateTimeZone( 'UTC' ), $budget ?? new EvaluationBudget() );

		return ( new TransformPipeline( CoreCatalog::create( $extra ) ) )->apply( $input, StrictJsonDecoder::for_configuration()->decode( $steps ), Path::root()->with( 'payload' )->with( 'transforms' ), $context );
	}

	/**
	 * The `code@pointer` of a failing chain.
	 *
	 * @param array     $extra Extra transformers.
	 * @param string    $steps Steps JSON.
	 * @param DataValue $input Input.
	 *
	 * @phpstan-param list<ScriptedTransformer> $extra
	 */
	private static function failure( array $extra, string $steps, DataValue $input ): string {
		try {
			self::apply( $extra, $steps, $input );
		} catch ( EvaluationException $e ) {
			self::assertStringNotContainsString( 'secret', $e->getMessage() );

			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( 'The chain did not fail.' );
	}

	public function test_steps_run_in_order(): void {
		$result = self::apply( array(), '[{"id":"text.trim","options":{}},{"id":"text.upper","options":{}},{"id":"text.truncate","options":{"max_characters":3}}]', DataValue::string( '  jodhpur ' ) );

		self::assertSame( 'JOD', $result->raw() );
	}

	public function test_missing_passes_through_until_a_step_accepts_it(): void {
		$spy = self::scripted( 'test.spy', static fn ( DataValue $input ): DataValue => $input );

		$result = self::apply( array( $spy ), '[{"id":"test.spy","options":{}},{"id":"text.default","options":{"value":"x"}},{"id":"text.upper","options":{}}]', DataValue::missing() );

		self::assertSame( 0, $spy->calls, 'Missing input never reaches a step that does not accept it.' );
		self::assertSame( 'X', $result->raw() );
		self::assertTrue( self::apply( array(), '[{"id":"text.trim","options":{}},{"id":"text.upper","options":{}}]', DataValue::missing() )->is_missing() );
	}

	public function test_empty_list_missing_reaches_the_end_of_the_chain(): void {
		$result = self::apply( array(), '[{"id":"collection.first","options":{}},{"id":"text.trim","options":{}}]', DataValue::list_of( array() ) );

		self::assertTrue( $result->is_missing(), 'The node policy then applies (1C).' );
	}

	public function test_runtime_types_are_checked_per_step(): void {
		self::assertSame( 'webhook_craft_transform_type_mismatch@/payload/transforms/1', self::failure( array(), '[{"id":"collection.first","options":{}},{"id":"text.trim","options":{}}]', DataValue::list_of( array( DataValue::integer( 1 ) ) ) ), 'A polymorphic output is checked at runtime.' );
		self::assertSame( 'webhook_craft_transform_type_mismatch@/payload/transforms/0', self::failure( array(), '[{"id":"text.trim","options":{}}]', DataValue::null() ), 'Null is a type error unless accepted.' );
		self::assertSame( 'webhook_craft_transform_type_mismatch@/payload/transforms/1', self::failure( array(), '[{"id":"number.to_json_number","options":{}},{"id":"type.string","options":{}}]', DataValue::integer( 1 ) ), 'Nothing accepts a JSON number.' );
	}

	public function test_options_are_checked_at_execution(): void {
		self::assertSame( 'webhook_craft_option_unknown@/payload/transforms/0/options', self::failure( array(), '[{"id":"text.trim","options":{"x":1}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_unknown_transformer@/payload/transforms/0/id', self::failure( array(), '[{"id":"text.nope","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_unknown_transformer@/payload/transforms/0/id', self::failure( array(), '[{"id":"text.regex","options":{}}]', DataValue::string( 'a' ) ), 'No regex transformer in the MVP (§8).' );
		self::assertSame( 'webhook_craft_invalid_region@/payload/transforms/0/options', self::failure( array(), '[{"id":"phone.normalize","options":{"region":"QQ"}}]', DataValue::string( '9876543210' ) ), 'Option rules beyond the schema run at execution too.' );
	}

	public function test_outputs_are_checked(): void {
		$liar    = self::scripted( 'test.liar', static fn (): DataValue => DataValue::integer( 1 ) );
		$vanish  = self::scripted( 'test.vanish', static fn (): DataValue => DataValue::missing() );
		$allowed = self::scripted( 'test.allowed', static fn (): DataValue => DataValue::missing(), array( ValueType::STRING ), array( ValueType::STRING ), true );

		self::assertSame( 'webhook_craft_transform_output_invalid@/payload/transforms/0', self::failure( array( $liar ), '[{"id":"test.liar","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_transform_output_invalid@/payload/transforms/0', self::failure( array( $vanish ), '[{"id":"test.vanish","options":{}}]', DataValue::string( 'a' ) ), 'Missing needs returns_missing.' );
		self::assertTrue( self::apply( array( $allowed ), '[{"id":"test.allowed","options":{}}]', DataValue::string( 'a' ) )->is_missing() );
	}

	public function test_transformer_failures_never_leak_messages(): void {
		$coded  = self::scripted( 'test.coded', static fn (): DataValue => throw new TransformException( 'webhook_craft_custom_failure' ) );
		$leaky  = self::scripted( 'test.leaky', static fn (): DataValue => throw new RuntimeException( 'secret 9876543210' ) );
		$broken = self::scripted( 'test.broken', static fn (): DataValue => throw new TypeError( 'secret' ) );
		$logic  = self::scripted( 'test.logic', static fn (): DataValue => throw new LogicException( 'webhook_craft_looks_like_a_code' ) );

		self::assertSame( 'webhook_craft_custom_failure@/payload/transforms/0', self::failure( array( $coded ), '[{"id":"test.coded","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_transform_failed@/payload/transforms/0', self::failure( array( $leaky ), '[{"id":"test.leaky","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_transform_failed@/payload/transforms/0', self::failure( array( $broken ), '[{"id":"test.broken","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_looks_like_a_code@/payload/transforms/0', self::failure( array( $logic ), '[{"id":"test.logic","options":{}}]', DataValue::string( 'a' ) ) );
	}

	public function test_evaluation_exceptions_from_a_transformer_are_rebuilt_at_the_step(): void {
		$elsewhere = EvaluationException::at( 'webhook_craft_custom_failure', Path::root()->with( 'synthetic' ) );
		$generic   = EvaluationException::at( 'secret 9876543210', Path::root()->with( 'synthetic' ) );
		$relocated = self::scripted( 'test.relocated', static fn (): DataValue => throw $elsewhere );
		$uncoded   = self::scripted( 'test.uncoded', static fn (): DataValue => throw $generic );

		self::assertSame( 'webhook_craft_custom_failure@/payload/transforms/0', self::failure( array( $relocated ), '[{"id":"test.relocated","options":{}}]', DataValue::string( 'a' ) ), 'The step location wins.' );
		self::assertSame( 'webhook_craft_evaluation_failed@/payload/transforms/0', self::failure( array( $uncoded ), '[{"id":"test.uncoded","options":{}}]', DataValue::string( 'a' ) ), 'A non-code message never survives.' );
	}

	public function test_string_outputs_are_checked_for_utf8_and_size(): void {
		$malformed = self::scripted( 'test.malformed', static fn (): DataValue => DataValue::string( "Jodhpur\xC3" ) );
		$oversized = self::scripted( 'test.oversized', static fn (): DataValue => DataValue::string( str_repeat( 'x', FlowSchema::MAX_BODY_BYTES + 1 ) ) );
		$at_limit  = self::scripted( 'test.at_limit', static fn (): DataValue => DataValue::string( str_repeat( 'x', FlowSchema::MAX_BODY_BYTES ) ) );

		self::assertSame( 'webhook_craft_invalid_utf8@/payload/transforms/0', self::failure( array( $malformed ), '[{"id":"test.malformed","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( 'webhook_craft_value_too_large@/payload/transforms/0', self::failure( array( $oversized ), '[{"id":"test.oversized","options":{}}]', DataValue::string( 'a' ) ) );
		self::assertSame( str_repeat( 'x', FlowSchema::MAX_BODY_BYTES ), self::apply( array( $at_limit ), '[{"id":"test.at_limit","options":{}}]', DataValue::string( 'a' ) )->raw(), 'The limit itself is allowed.' );
	}

	public function test_string_inputs_are_bounded_before_any_transformer_runs(): void {
		$length   = self::scripted( 'test.length', static fn ( DataValue $input ): DataValue => DataValue::integer( is_string( $input->raw() ) ? strlen( $input->raw() ) : -1 ), array( ValueType::STRING ), array( ValueType::INTEGER ) );
		$at_limit = DataValue::string( str_repeat( '7', FlowSchema::MAX_BODY_BYTES ) );
		$over     = DataValue::string( str_repeat( '7', FlowSchema::MAX_BODY_BYTES + 1 ) );
		$unmapped = '[{"id":"value.map","options":{"pairs":[{"from":"cod","to":"Cash"}],"unmatched":"null"}}]';

		self::assertSame( 'webhook_craft_value_too_large@/payload/transforms/0', self::failure( array( $length ), '[{"id":"test.length","options":{}}]', $over ) );
		self::assertSame( 0, $length->calls, 'An oversized input never reaches the transformer.' );
		self::assertSame( 'webhook_craft_value_too_large@/payload/transforms/0', self::failure( array(), $unmapped, $over ), 'A built-in that returns null.' );
		self::assertSame( 'webhook_craft_value_too_large@/payload/transforms/0', self::failure( array(), '[{"id":"type.decimal","options":{}}]', $over ), 'A built-in that returns a decimal.' );

		self::assertSame( FlowSchema::MAX_BODY_BYTES, self::apply( array( $length ), '[{"id":"test.length","options":{}}]', $at_limit )->raw(), 'The limit itself is allowed.' );
		self::assertSame( 1, $length->calls );
		self::assertSame( ValueType::NULL, self::apply( array(), $unmapped, $at_limit )->type() );
	}

	public function test_each_step_consumes_the_shared_budget(): void {
		$budget = new EvaluationBudget( 3 );
		self::apply( array(), '[{"id":"text.trim","options":{}},{"id":"text.upper","options":{}}]', DataValue::string( 'a' ), $budget );
		self::assertSame( 2, $budget->operations_used() );

		try {
			self::apply( array(), '[{"id":"text.trim","options":{}},{"id":"text.upper","options":{}}]', DataValue::string( 'a' ), $budget );
			self::fail( 'Budget not enforced.' );
		} catch ( EvaluationException $e ) {
			self::assertSame( 'webhook_craft_operation_budget_exceeded', $e->getMessage() );
			self::assertSame( '/payload/transforms/1', $e->pointer );
		}
	}
}
