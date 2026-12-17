<?php
/**
 * Flow compiler tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Payload;

use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationTrace;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Payload\CompilationResult;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PhoneNormalizeFixtureDouble;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Covers flow compilation end to end: the pilot fixture (docs/PHASE_1_PLAN.md 1C, ARCHITECTURE.md
 * §16 A), conditions before payload, validation and trigger checks, shared per-event reads,
 * redaction and determinism.
 */
final class FlowCompilerTest extends TestCase {

	private const FLOW     = 'tests/Fixtures/flows/order-pilot.v1.json';
	private const PAYLOAD  = 'tests/Fixtures/expected/order-pilot.payload.json';
	private const TRACE    = 'tests/Fixtures/expected/order-pilot.trace.json';
	private const JSON_OUT = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

	/**
	 * The pilot flow as stdClass objects.
	 */
	private static function pilot_flow(): stdClass {
		$flow = json_decode( PilotCatalog::fixture( self::FLOW ), false, 512, JSON_THROW_ON_ERROR );
		self::assertInstanceOf( stdClass::class, $flow );

		return $flow;
	}

	/**
	 * Compiles a flow.
	 *
	 * @param stdClass               $flow       Flow.
	 * @param PilotCatalog|null      $catalog    Catalog; the runtime pilot catalog by default.
	 * @param EvaluationTrace|null   $trace      Trace collector.
	 * @param string                 $trigger    Event trigger.
	 * @param FlowCompiler|null      $compiler   Compiler to reuse.
	 * @param ResolutionContext|null $resolution Event context to reuse.
	 */
	private static function compile(
		stdClass $flow,
		?PilotCatalog $catalog = null,
		?EvaluationTrace $trace = null,
		string $trigger = 'wc.order.submitted',
		?FlowCompiler $compiler = null,
		?ResolutionContext $resolution = null
	): CompilationResult {
		$catalog  ??= PilotCatalog::runtime();
		$compiler ??= new FlowCompiler( $catalog->catalog );
		$context    = EvaluationContext::create( new FixedClock(), 'en_IN', new DateTimeZone( 'Asia/Kolkata' ), $trace );
		$definition = StrictJsonDecoder::for_configuration()->decode( json_encode( $flow, self::JSON_OUT ) );

		return $compiler->compile( $definition, $resolution ?? new ResolutionContext( PilotCatalog::order_event( $trigger ) ), $context );
	}

	/**
	 * The `code@pointer` of a failing compilation.
	 *
	 * @param stdClass          $flow    Flow.
	 * @param PilotCatalog|null $catalog Catalog.
	 * @param string            $trigger Event trigger.
	 */
	private static function failure( stdClass $flow, ?PilotCatalog $catalog = null, string $trigger = 'wc.order.submitted' ): string {
		try {
			self::compile( $flow, $catalog, null, $trigger );
		} catch ( EvaluationException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( 'The compilation did not fail.' );
	}

	public function test_the_pilot_fixture_compiles_to_the_expected_bytes_and_trace(): void {
		$catalog = PilotCatalog::runtime();
		$trace   = new EvaluationTrace();
		$result  = self::compile( self::pilot_flow(), $catalog, $trace );

		$expected = JsonSerializer::for_payloads()->serialize( StrictJsonDecoder::for_configuration()->decode( PilotCatalog::fixture( self::PAYLOAD ) ) );

		self::assertTrue( $result->matched );
		self::assertSame( $expected, JsonSerializer::for_payloads()->serialize( $result->payload() ), 'Byte for byte after canonical serialization.' );
		self::assertSame( Sensitivity::PERSONAL, $result->sensitivity, 'The payload carries the customer name and phone.' );

		$expected_trace = json_decode( PilotCatalog::fixture( self::TRACE ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $expected_trace );
		self::assertSame( $expected_trace['entries'], $trace->entries() );
		self::assertSame( $expected_trace['truncated'], $trace->is_truncated() );

		self::assertSame( 1, $catalog->phone->calls, 'The phone step ran once, on the fixture double.' );
		self::assertSame( 0, $catalog->phone->unexpected_calls );
	}

	public function test_the_phone_fixture_double_normalizes_nothing_else(): void {
		$catalog = PilotCatalog::runtime( array( 'order.billing.phone' => DataValue::string( '09876543210' ) ) );

		self::assertSame( 'webhook_craft_transform_failed@/payload/entries/2/value/transforms/0', self::failure( self::pilot_flow(), $catalog ) );
		self::assertSame( 1, $catalog->phone->unexpected_calls );

		$flow = self::pilot_flow();

		$flow->payload->entries[2]->value->transforms[0]->options->format = 'digits';

		$other = PilotCatalog::runtime();
		self::assertSame( 'webhook_craft_transform_failed@/payload/entries/2/value/transforms/0', self::failure( $flow, $other ), 'Other options fail too.' );
		self::assertSame( PhoneNormalizeFixtureDouble::OUTPUT, '+919876543210' );
	}

	public function test_the_trace_never_holds_personal_values(): void {
		$trace = new EvaluationTrace();
		self::compile( self::pilot_flow(), null, $trace );

		$text = json_encode( $trace->entries(), self::JSON_OUT );
		foreach ( array( 'ramesh', 'sharma', '9876543210', 'customer@example.com' ) as $personal ) {
			self::assertStringNotContainsString( $personal, $text );
		}
	}

	public function test_the_trace_shows_branches_short_circuits_and_policies(): void {
		$catalog = PilotCatalog::runtime();
		$trace   = new EvaluationTrace();
		$flow    = self::pilot_flow();

		$rule = static fn ( string $ref, string $operator, ?string $value ): stdClass => (object) array_merge(
			array(
				'kind'     => 'rule',
				'left'     => (object) array(
					'kind' => 'field',
					'ref'  => $ref,
				),
				'operator' => $operator,
			),
			null === $value ? array() : array(
				'right' => (object) array(
					'kind'  => 'literal',
					'value' => $value,
				),
			)
		);

		$flow->conditions = (object) array(
			'kind'     => 'group',
			'mode'     => 'any',
			'children' => array( $rule( 'order.shipping.phone', 'exists', null ), $rule( 'order.status', 'equals', 'processing' ), $rule( 'order.billing.email', 'exists', null ) ),
		);

		$flow->payload->entries[2]->value = (object) array(
			'kind'       => 'field',
			'ref'        => 'order.shipping.phone',
			'on_missing' => 'omit',
		);

		$result = self::compile( $flow, $catalog, $trace );

		self::assertSame( '{"order_number":"1042","customer_name":"ramesh sharma","total":"849.00","currency":"INR","items":[{"name":"Ker Sangri Pickle","qty":2},{"name":"Lahsun Chutney","qty":1}],"product_summary":"Ker Sangri Pickle × 2\nLahsun Chutney × 1"}', JsonSerializer::for_payloads()->serialize( $result->payload() ) );

		$steps = array();
		foreach ( $trace->entries() as $entry ) {
			$steps[] = $entry['pointer'] . ' ' . $entry['step'] . ' ' . json_encode( $entry['attributes'], self::JSON_OUT );
		}

		self::assertContains( '/conditions/children/0 condition.rule {"operator":"exists","result":false,"missing":"left"}', $steps );
		self::assertContains( '/conditions/children/1 condition.rule {"operator":"equals","result":true}', $steps );
		self::assertContains( '/conditions/children/2 condition.skipped []', $steps );
		self::assertContains( '/conditions condition.group {"mode":"any","result":true}', $steps );
		self::assertContains( '/payload/entries/2/value missing.policy {"policy":"omit","sensitivity":"personal"}', $steps );
		self::assertArrayNotHasKey( 'order.billing.email', $catalog->providers['order']->calls, 'A short-circuited rule is never evaluated.' );
	}

	public function test_unmatched_conditions_compile_no_payload(): void {
		$catalog = PilotCatalog::runtime( array( 'order.status' => DataValue::string( 'checkout-draft' ) ) );
		$result  = self::compile( self::pilot_flow(), $catalog );

		self::assertFalse( $result->matched );
		self::assertSame( array( 'order.status' => 1 ), $catalog->providers['order']->calls, 'Payload fields are never resolved.' );

		$this->expectException( LogicException::class );
		$result->payload();
	}

	public function test_null_conditions_match_every_event(): void {
		$flow = self::pilot_flow();

		$flow->conditions = null;

		self::assertTrue( self::compile( $flow )->matched );
	}

	public function test_invalid_definitions_are_rejected_before_any_read(): void {
		$catalog = PilotCatalog::runtime();
		$flow    = self::pilot_flow();

		$flow->payload->entries[0]->value->ref = 'order.unknown';

		self::assertSame( 'webhook_craft_definition_invalid@', self::failure( $flow, $catalog ) );
		self::assertSame( array(), $catalog->providers['order']->calls );
	}

	public function test_the_event_must_belong_to_the_flow_trigger(): void {
		self::assertSame( 'webhook_craft_trigger_mismatch@/trigger/id', self::failure( self::pilot_flow(), null, 'wp.post.published' ) );
	}

	public function test_flows_compiled_for_one_event_share_their_reads(): void {
		$catalog    = PilotCatalog::runtime();
		$compiler   = new FlowCompiler( $catalog->catalog );
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		$first  = self::compile( self::pilot_flow(), $catalog, null, 'wc.order.submitted', $compiler, $resolution );
		$second = self::compile( self::pilot_flow(), $catalog, null, 'wc.order.submitted', $compiler, $resolution );

		self::assertTrue( $first->payload()->equals( $second->payload() ) );
		self::assertSame( 1, $catalog->providers['order']->calls['order.number'], 'Each root field is resolved once per event.' );
		self::assertSame( 1, $catalog->providers['order']->calls['order.items'] );
	}

	public function test_errors_carry_codes_and_pointers_only(): void {
		$catalog = PilotCatalog::runtime( array( 'order.billing.full_name' => DataValue::integer( 7 ) ) );

		self::assertSame( 'webhook_craft_provider_type_mismatch@/payload/entries/1/value/ref', self::failure( self::pilot_flow(), $catalog ) );
	}
}
