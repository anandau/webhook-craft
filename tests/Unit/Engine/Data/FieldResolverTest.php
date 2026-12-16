<?php
/**
 * Field resolver tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Data;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Engine\Catalog\FieldCatalog;
use WPVibes\WebhookCraft\Engine\Data\FieldReference;
use WPVibes\WebhookCraft\Engine\Data\FieldResolver;
use WPVibes\WebhookCraft\Engine\Data\Scope;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationBudget;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationTrace;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;
use WPVibes\WebhookCraft\Tests\Support\SyntheticProvider;

/**
 * Covers root, item and index resolution, memoization, type checks and sensitivity.
 */
final class FieldResolverTest extends TestCase {

	/**
	 * Evaluation context with a fresh budget.
	 *
	 * @param EvaluationBudget|null $budget Budget.
	 * @param EvaluationTrace|null  $trace  Trace.
	 */
	private function evaluation( ?EvaluationBudget $budget = null, ?EvaluationTrace $trace = null ): EvaluationContext {
		return new EvaluationContext( new FixedClock(), 'en_US', new DateTimeZone( 'Asia/Kolkata' ), $budget ?? new EvaluationBudget(), $trace );
	}

	/**
	 * Resolves a reference at root scope.
	 *
	 * @param PilotCatalog           $pilot      Catalog.
	 * @param string                 $reference  Reference.
	 * @param ResolutionContext|null $resolution Resolution context.
	 * @param EvaluationContext|null $evaluation Evaluation context.
	 */
	private function resolve( PilotCatalog $pilot, string $reference, ?ResolutionContext $resolution = null, ?EvaluationContext $evaluation = null ): DataValue {
		return ( new FieldResolver( $pilot->catalog ) )->resolve(
			FieldReference::parse( $reference ),
			Scope::root(),
			$resolution ?? new ResolutionContext( PilotCatalog::order_event() ),
			$evaluation ?? $this->evaluation(),
			Path::root()->with( 'payload' )
		)->value;
	}

	/**
	 * Asserts an evaluation error.
	 *
	 * @param string   $code     Code.
	 * @param callable $callback Callback.
	 */
	private function assert_fails( string $code, callable $callback ): void {
		try {
			$callback();
			self::fail( 'Expected ' . $code );
		} catch ( EvaluationException $e ) {
			self::assertSame( $code, $e->getMessage() );
			self::assertSame( '/payload', $e->pointer );
		}
	}

	public function test_resolves_typed_pilot_fields(): void {
		$pilot = new PilotCatalog();

		self::assertSame( '1042', $this->resolve( $pilot, 'order.number' )->raw() );
		self::assertSame( ValueType::STRING, $this->resolve( $pilot, 'order.number' )->type() );
		self::assertSame( ValueType::DECIMAL, $this->resolve( $pilot, 'order.total' )->type() );
		self::assertSame( '849.00', $this->resolve( $pilot, 'order.total' )->raw() );
		self::assertSame( ValueType::DATETIME, $this->resolve( $pilot, 'order.created_at' )->type() );
		self::assertSame( 1042, $this->resolve( $pilot, 'order.id' )->raw() );
	}

	public function test_preserves_missing_null_zero_and_empty_list(): void {
		$pilot = new PilotCatalog();

		self::assertTrue( $this->resolve( $pilot, 'order.shipping.phone' )->is_missing(), 'Absent field is missing.' );
		self::assertSame( ValueType::NULL, $this->resolve( $pilot, 'order.paid_at' )->type(), 'Explicit null stays null.' );
		self::assertSame( 0, $this->resolve( $pilot, 'order.customer_id' )->raw(), 'Guest customer ID stays integer zero.' );
		self::assertSame( ValueType::LIST, $this->resolve( $pilot, 'order.coupons' )->type() );
		self::assertSame( array(), $this->resolve( $pilot, 'order.coupons' )->list_items() );
	}

	public function test_false_empty_string_and_unicode_pass_through(): void {
		$pilot = new PilotCatalog(
			true,
			array(
				'order.billing.full_name' => DataValue::string( 'रमेश शर्मा' ),
				'order.status'            => DataValue::string( '' ),
			)
		);

		self::assertSame( 'रमेश शर्मा', $this->resolve( $pilot, 'order.billing.full_name' )->raw() );
		self::assertSame( '', $this->resolve( $pilot, 'order.status' )->raw() );
	}

	public function test_memoizes_root_fields_per_event(): void {
		$pilot      = new PilotCatalog();
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		$this->resolve( $pilot, 'order.number', $resolution );
		$this->resolve( $pilot, 'order.number', $resolution );
		$this->resolve( $pilot, 'order.shipping.phone', $resolution );
		$this->resolve( $pilot, 'order.shipping.phone', $resolution );

		self::assertSame( 1, $pilot->providers['order']->calls['order.number'] );
		self::assertSame( 1, $pilot->providers['order']->calls['order.shipping.phone'], 'Missing is memoized too.' );
		self::assertSame( 2, $resolution->remembered_count() );

		$this->resolve( $pilot, 'order.number', new ResolutionContext( PilotCatalog::order_event() ) );
		self::assertSame( 2, $pilot->providers['order']->calls['order.number'], 'A new event resolves again.' );
	}

	public function test_every_resolution_consumes_budget(): void {
		$pilot      = new PilotCatalog();
		$budget     = new EvaluationBudget( 2 );
		$evaluation = $this->evaluation( $budget );
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		$this->resolve( $pilot, 'order.number', $resolution, $evaluation );
		$this->resolve( $pilot, 'order.number', $resolution, $evaluation );

		$this->assert_fails( 'webhook_craft_operation_budget_exceeded', fn () => $this->resolve( $pilot, 'order.number', $resolution, $evaluation ) );
	}

	public function test_unknown_field_and_unavailable_provider(): void {
		$pilot = new PilotCatalog();
		$this->assert_fails( 'webhook_craft_unknown_field', fn () => $this->resolve( $pilot, 'order.nonexistent' ) );

		$unsupported = new PilotCatalog( false );
		$this->assert_fails( 'webhook_craft_provider_unavailable', fn () => $this->resolve( $unsupported, 'order.number' ) );
	}

	public function test_provider_exceptions_become_one_safe_code(): void {
		$failing = new PilotCatalog( true, array(), array(), true );

		try {
			$this->resolve( $failing, 'order.number' );
			self::fail( 'Provider failure was not reported.' );
		} catch ( EvaluationException $e ) {
			self::assertSame( 'webhook_craft_provider_failed', $e->getMessage() );
			self::assertStringNotContainsString( '9876543210', $e->getMessage() );
			self::assertInstanceOf( \RuntimeException::class, $e->getPrevious(), 'The cause stays attached for diagnostics.' );
		}
	}

	public function test_fields_outside_the_trigger_providers_are_unavailable(): void {
		$pilot = new PilotCatalog();

		$this->assert_fails( 'webhook_craft_field_not_available_for_trigger', fn () => $this->resolve( $pilot, 'post.title' ) );
	}

	public function test_rejects_provider_type_and_null_violations(): void {
		$wrong_type = new PilotCatalog( true, array( 'order.total' => DataValue::string( '849.00' ) ) );
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $this->resolve( $wrong_type, 'order.total' ) );

		$integer_for_decimal = new PilotCatalog( true, array( 'order.total' => DataValue::integer( 849 ) ) );
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $this->resolve( $integer_for_decimal, 'order.total' ) );

		$null_not_allowed = new PilotCatalog( true, array( 'order.number' => DataValue::null() ) );
		$this->assert_fails( 'webhook_craft_provider_null_not_allowed', fn () => $this->resolve( $null_not_allowed, 'order.number' ) );

		$object_for_list = new PilotCatalog( true, array( 'order.coupons' => DataValue::object_of( array() ) ) );
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $this->resolve( $object_for_list, 'order.coupons' ) );
	}

	public function test_item_and_index_resolve_only_in_element_scope(): void {
		$pilot    = new PilotCatalog();
		$resolver = new FieldResolver( $pilot->catalog );
		$items    = $this->resolve( $pilot, 'order.items' )->list_items();
		$scope    = Scope::element( $items[1], 1, PilotCatalog::item_schema() );
		$context  = new ResolutionContext( PilotCatalog::order_event() );
		$path     = Path::root()->with( 'payload' );

		$name = $resolver->resolve( FieldReference::parse( 'item.name' ), $scope, $context, $this->evaluation(), $path );
		self::assertSame( 'Lahsun Chutney', $name->value->raw() );

		$quantity = $resolver->resolve( FieldReference::parse( 'item.quantity' ), $scope, $context, $this->evaluation(), $path );
		self::assertSame( 1, $quantity->value->raw() );

		$sku = $resolver->resolve( FieldReference::parse( 'item.sku' ), $scope, $context, $this->evaluation(), $path );
		self::assertSame( ValueType::NULL, $sku->value->type(), 'Nullable item field keeps explicit null.' );

		$index = $resolver->resolve( FieldReference::parse( 'index' ), $scope, $context, $this->evaluation(), $path );
		self::assertSame( 1, $index->value->raw() );

		$total = $resolver->resolve( FieldReference::parse( 'item.total' ), $scope, $context, $this->evaluation(), $path );
		self::assertSame( ValueType::DECIMAL, $total->value->type() );

		$root = $resolver->resolve( FieldReference::parse( 'order.number' ), $scope, $context, $this->evaluation(), $path );
		self::assertSame( '1042', $root->value->raw(), 'Root fields stay available inside iteration.' );

		$this->assert_fails( 'webhook_craft_reference_out_of_scope', fn () => $this->resolve( $pilot, 'item.name' ) );
		$this->assert_fails( 'webhook_craft_reference_out_of_scope', fn () => $this->resolve( $pilot, 'index' ) );
	}

	public function test_item_scope_errors(): void {
		$pilot    = new PilotCatalog();
		$resolver = new FieldResolver( $pilot->catalog );
		$context  = new ResolutionContext( PilotCatalog::order_event() );
		$path     = Path::root()->with( 'payload' );
		$element  = DataValue::object_of( array( 'name' => DataValue::string( 'x' ) ) );

		$cases = array(
			'webhook_craft_item_schema_unknown'    => array( Scope::element( $element, 0, null ), 'item.name' ),
			'webhook_craft_unknown_item_field'     => array( Scope::element( $element, 0, PilotCatalog::item_schema() ), 'item.colour' ),
			'webhook_craft_item_not_object'        => array( Scope::element( DataValue::string( 'x' ), 0, PilotCatalog::item_schema() ), 'item.name' ),
			'webhook_craft_provider_type_mismatch' => array( Scope::element( DataValue::object_of( array( 'quantity' => DataValue::string( '2' ) ) ), 0, PilotCatalog::item_schema() ), 'item.quantity' ),
		);

		foreach ( $cases as $code => $case ) {
			$this->assert_fails( $code, fn () => $resolver->resolve( FieldReference::parse( $case[1] ), $case[0], $context, $this->evaluation(), $path ) );
		}

		$absent = $resolver->resolve( FieldReference::parse( 'item.sku' ), Scope::element( $element, 0, PilotCatalog::item_schema() ), $context, $this->evaluation(), $path );
		self::assertTrue( $absent->value->is_missing(), 'An absent item field is missing, not null.' );
	}

	public function test_sensitivity_propagates_to_the_evaluation(): void {
		$pilot      = new PilotCatalog();
		$evaluation = $this->evaluation();
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		$this->resolve( $pilot, 'order.number', $resolution, $evaluation );
		self::assertSame( Sensitivity::STANDARD, $evaluation->sensitivity() );

		$this->resolve( $pilot, 'order.billing.phone', $resolution, $evaluation );
		self::assertSame( Sensitivity::PERSONAL, $evaluation->sensitivity() );

		$this->resolve( $pilot, 'order.number', $resolution, $evaluation );
		self::assertSame( Sensitivity::PERSONAL, $evaluation->sensitivity(), 'Sensitivity never decreases.' );
	}

	public function test_trace_records_steps_without_values(): void {
		$pilot = new PilotCatalog();
		$trace = new EvaluationTrace();

		$this->resolve( $pilot, 'order.billing.phone', null, $this->evaluation( null, $trace ) );

		self::assertSame(
			array(
				array(
					'pointer'    => '/payload',
					'step'       => 'field.resolved',
					'attributes' => array(
						'kind'    => 'root',
						'missing' => false,
					),
				),
			),
			$trace->entries()
		);
		self::assertStringNotContainsString( '9876543210', (string) json_encode( $trace->entries() ) );
	}

	public function test_catalog_rejects_reserved_provider_ids_and_duplicate_fields(): void {
		foreach ( array( 'item', 'index' ) as $reserved ) {
			$registry = new Registry( DataProviderInterface::class );
			$registry->register( new SyntheticProvider( new ProviderDefinition( $reserved, 'Reserved', array() ), array() ) );
			$registry->freeze();

			try {
				new FieldCatalog( $registry );
				self::fail( 'Accepted reserved provider ID ' . $reserved );
			} catch ( RegistryException $e ) {
				self::assertSame( 'webhook_craft_reserved_provider_id', $e->getMessage() );
			}
		}
	}

	public function test_catalog_lookup(): void {
		$pilot = new PilotCatalog();

		self::assertInstanceOf( FieldDefinition::class, $pilot->catalog->fields()->field( 'order.items' ) );
		self::assertNull( $pilot->catalog->fields()->field( 'order.unknown' ) );
		self::assertSame( 'order', $pilot->catalog->fields()->provider( 'order.items' )?->definition()->id() );
		self::assertNull( $pilot->catalog->trigger( 'wc.order.unknown' ) );
		self::assertNull( $pilot->catalog->transformer( 'text.unknown' ) );
		self::assertNull( $pilot->catalog->operator( 'unknown' ) );
	}
}
