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
use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Catalog\FieldCatalog;
use WPVibes\WebhookCraft\Engine\Data\FieldReference;
use WPVibes\WebhookCraft\Engine\Data\FieldResolver;
use WPVibes\WebhookCraft\Engine\Data\Scope;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationBudget;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationTrace;
use WPVibes\WebhookCraft\Tests\Support\FakeTrigger;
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
	 * @param FieldResolver|null     $resolver   Resolver (a fresh one by default).
	 */
	private function resolve( PilotCatalog $pilot, string $reference, ?ResolutionContext $resolution = null, ?EvaluationContext $evaluation = null, ?FieldResolver $resolver = null ): DataValue {
		return ( $resolver ?? new FieldResolver( $pilot->catalog ) )->resolve(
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

	public function test_memoizes_root_fields_per_event_inside_the_resolver(): void {
		$pilot      = new PilotCatalog();
		$resolver   = new FieldResolver( $pilot->catalog );
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		$this->resolve( $pilot, 'order.number', $resolution, null, $resolver );
		$this->resolve( $pilot, 'order.number', $resolution, null, $resolver );
		$this->resolve( $pilot, 'order.shipping.phone', $resolution, null, $resolver );
		$this->resolve( $pilot, 'order.shipping.phone', $resolution, null, $resolver );

		self::assertSame( 1, $pilot->providers['order']->calls['order.number'] );
		self::assertSame( 1, $pilot->providers['order']->calls['order.shipping.phone'], 'Missing is memoized too.' );
		self::assertSame( 2, $resolver->memoized_count( $resolution ) );

		$other = new ResolutionContext( PilotCatalog::order_event() );
		$this->resolve( $pilot, 'order.number', $other, null, $resolver );
		self::assertSame( 2, $pilot->providers['order']->calls['order.number'], 'A new event resolves again.' );
		self::assertSame( 1, $resolver->memoized_count( $other ) );
	}

	public function test_memoized_values_are_rechecked_on_every_read(): void {
		$pilot      = new PilotCatalog();
		$resolver   = new FieldResolver( $pilot->catalog );
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		self::assertSame( '1042', $this->resolve( $pilot, 'order.number', $resolution, null, $resolver )->raw() );

		// Memo entries are per event: the same field for an event of another trigger is still checked.
		$post_event = new ResolutionContext( PilotCatalog::order_event( 'wp.post.published' ) );
		$this->assert_fails( 'webhook_craft_field_not_available_for_trigger', fn () => $this->resolve( $pilot, 'order.number', $post_event, null, $resolver ) );

		// The provider-facing context exposes the event only, so it cannot seed the memo.
		self::assertSame( array( 'event' ), array_keys( get_object_vars( $resolution ) ) );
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

	public function test_provider_failures_become_one_safe_code_without_a_chain(): void {
		foreach ( array( 'resolve_exception', 'resolve_type_error', 'supports_error' ) as $mode ) {
			$failing = new PilotCatalog( true, array(), array(), $mode );

			try {
				$this->resolve( $failing, 'order.number' );
				self::fail( 'Provider failure was not reported: ' . $mode );
			} catch ( EvaluationException $e ) {
				self::assertSame( 'webhook_craft_provider_failed', $e->getMessage(), $mode );
				self::assertSame( '/payload', $e->pointer );
				self::assertNull( $e->getPrevious(), 'No provider exception is chained: ' . $mode );

				$dump = (string) $e;
				foreach ( array( '9876543210', 'secret-token-value', 'customer@example.com', 'Platform error' ) as $leak ) {
					self::assertStringNotContainsString( $leak, $dump, $mode );
				}
			}
		}
	}

	public function test_provider_failure_is_not_memoized_as_a_value(): void {
		$pilot      = new PilotCatalog( true, array(), array(), 'resolve_exception' );
		$resolver   = new FieldResolver( $pilot->catalog );
		$resolution = new ResolutionContext( PilotCatalog::order_event() );

		$this->assert_fails( 'webhook_craft_provider_failed', fn () => $this->resolve( $pilot, 'order.number', $resolution, null, $resolver ) );
		$this->assert_fails( 'webhook_craft_provider_failed', fn () => $this->resolve( $pilot, 'order.number', $resolution, null, $resolver ) );
		self::assertSame( 0, $resolver->memoized_count( $resolution ) );
	}

	public function test_rejected_values_are_not_memoized_and_a_retry_succeeds(): void {
		$cases = array(
			'webhook_craft_provider_type_mismatch'    => array( 'order.total', DataValue::string( '849.00' ) ),
			'webhook_craft_provider_null_not_allowed' => array( 'order.number', DataValue::null() ),
		);

		foreach ( $cases as $code => $case ) {
			$pilot      = new PilotCatalog();
			$resolver   = new FieldResolver( $pilot->catalog );
			$resolution = new ResolutionContext( PilotCatalog::order_event() );
			$provider   = $pilot->providers['order'];

			$provider->sequence[ $case[0] ] = array( $case[1] );

			$this->assert_fails( $code, fn () => $this->resolve( $pilot, $case[0], $resolution, null, $resolver ) );
			self::assertSame( 0, $resolver->memoized_count( $resolution ), 'A rejected value is not cached: ' . $code );

			self::assertFalse( $this->resolve( $pilot, $case[0], $resolution, null, $resolver )->is_missing(), 'The retry in the same context succeeds: ' . $code );
			self::assertSame( 2, $provider->calls[ $case[0] ], 'The retry asked the provider again: ' . $code );
			self::assertSame( 1, $resolver->memoized_count( $resolution ) );
		}
	}

	public function test_referenced_list_slots_cannot_change_a_resolved_value(): void {
		foreach ( array( DataValue::integer( 5 ), DataValue::string( 'OTHER' ) ) as $replacement ) {
			$slot       = DataValue::string( 'DIWALI10' );
			$pilot      = new PilotCatalog( true, array( 'order.coupons' => DataValue::list_of( array( &$slot ) ) ) );
			$resolver   = new FieldResolver( $pilot->catalog );
			$resolution = new ResolutionContext( PilotCatalog::order_event() );

			self::assertSame( 'DIWALI10', $this->resolve( $pilot, 'order.coupons', $resolution, null, $resolver )->list_items()[0]->raw() );

			$slot = $replacement;

			self::assertSame( 'DIWALI10', $this->resolve( $pilot, 'order.coupons', $resolution, null, $resolver )->list_items()[0]->raw(), 'The memoized list keeps its snapshot.' );
			self::assertSame( 'DIWALI10', $this->resolve( $pilot, 'order.coupons' )->list_items()[0]->raw(), 'A fresh resolver sees the same snapshot.' );
			self::assertSame( 2, $pilot->providers['order']->calls['order.coupons'], 'One call per resolver; the memoized read made none.' );
		}
	}

	public function test_typed_lists_check_every_element(): void {
		$mixed = new PilotCatalog( true, array( 'order.coupons' => DataValue::list_of( array( DataValue::string( 'DIWALI10' ), DataValue::integer( 5 ) ) ) ) );
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $this->resolve( $mixed, 'order.coupons' ) );

		$null_element = new PilotCatalog( true, array( 'order.coupons' => DataValue::list_of( array( DataValue::null() ) ) ) );
		$this->assert_fails( 'webhook_craft_provider_null_not_allowed', fn () => $this->resolve( $null_element, 'order.coupons' ) );

		$untyped = new PilotCatalog( true, array( 'order.notes' => DataValue::list_of( array( DataValue::integer( 1 ), DataValue::string( 'x' ), DataValue::null() ) ) ) );
		self::assertCount( 3, $this->resolve( $untyped, 'order.notes' )->list_items(), 'A list without an element type is not inspected.' );
	}

	public function test_object_elements_check_present_declared_members_only(): void {
		$mistyped = new PilotCatalog(
			true,
			array( 'order.items' => DataValue::list_of( array( DataValue::object_of( array( 'quantity' => DataValue::string( '2' ) ) ) ) ) )
		);
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $this->resolve( $mistyped, 'order.items' ) );

		$null_member = new PilotCatalog(
			true,
			array( 'order.items' => DataValue::list_of( array( DataValue::object_of( array( 'name' => DataValue::null() ) ) ) ) )
		);
		$this->assert_fails( 'webhook_craft_provider_null_not_allowed', fn () => $this->resolve( $null_member, 'order.items' ) );

		$not_object = new PilotCatalog( true, array( 'order.items' => DataValue::list_of( array( DataValue::string( 'x' ) ) ) ) );
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $this->resolve( $not_object, 'order.items' ) );

		$element = DataValue::object_of(
			array(
				'name'   => DataValue::string( 'Ker Sangri Pickle' ),
				'colour' => DataValue::integer( 3 ),
			)
		);

		$sparse = new PilotCatalog( true, array( 'order.items' => DataValue::list_of( array( $element ) ) ) );
		$items  = $this->resolve( $sparse, 'order.items' )->list_items();
		self::assertTrue( $items[0]->object_get( 'quantity' )->is_missing(), 'Absent members stay absent.' );
		self::assertSame( 3, $items[0]->object_get( 'colour' )->raw(), 'Undeclared members are preserved.' );

		$pilot    = new PilotCatalog();
		$resolver = new FieldResolver( $pilot->catalog );
		$context  = new ResolutionContext( PilotCatalog::order_event() );
		$bad      = Scope::element( DataValue::object_of( array( 'quantity' => DataValue::string( '2' ) ) ), 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD );
		$this->assert_fails( 'webhook_craft_provider_type_mismatch', fn () => $resolver->resolve( FieldReference::parse( 'item' ), $bad, $context, $this->evaluation(), Path::root()->with( 'payload' ) ) );
	}

	public function test_structural_checks_are_bounded(): void {
		$codes = array_fill( 0, FlowSchema::MAX_JSON_VALUES + 1, DataValue::string( 'X' ) );
		$huge  = new PilotCatalog( true, array( 'order.coupons' => DataValue::list_of( $codes ) ) );
		$this->assert_fails( 'webhook_craft_provider_value_too_large', fn () => $this->resolve( $huge, 'order.coupons' ) );

		$at_limit = new PilotCatalog( true, array( 'order.coupons' => DataValue::list_of( array_slice( $codes, 1 ) ) ) );
		self::assertCount( FlowSchema::MAX_JSON_VALUES, $this->resolve( $at_limit, 'order.coupons' )->list_items() );
	}

	public function test_whole_values_carry_the_highest_contained_sensitivity(): void {
		$email   = new FieldDefinition( 'email', 'Email', ValueType::STRING, false, Sensitivity::PERSONAL );
		$name    = new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD );
		$contact = new FieldDefinition( 'contacts', 'Contacts', ValueType::LIST, false, Sensitivity::STANDARD, '', array( $name, $email ) );
		$schema  = array( $name, $contact );
		$guests  = new FieldDefinition( 'order.guests', 'Guests', ValueType::LIST, false, Sensitivity::STANDARD, '', $schema );

		$person = DataValue::object_of(
			array(
				'name'  => DataValue::string( 'Synthetic Guest' ),
				'email' => DataValue::string( 'guest@example.test' ),
			)
		);

		$guest = DataValue::object_of(
			array(
				'name'     => DataValue::string( 'Synthetic Guest' ),
				'contacts' => DataValue::list_of( array( $person ) ),
			)
		);

		$resolver   = new FieldResolver( self::single_field_catalog( $guests, DataValue::list_of( array( $guest ) ) ) );
		$context    = new ResolutionContext( PilotCatalog::order_event() );
		$path       = Path::root()->with( 'payload' );
		$evaluation = $this->evaluation();

		$read = function ( string $reference, Scope $scope, ?EvaluationContext $evaluation = null ) use ( $resolver, $context, $path ): Sensitivity {
			return $resolver->resolve( FieldReference::parse( $reference ), $scope, $context, $evaluation ?? $this->evaluation(), $path )->sensitivity;
		};

		self::assertSame( Sensitivity::PERSONAL, $contact->contained_sensitivity() );
		self::assertSame( Sensitivity::PERSONAL, $guests->contained_sensitivity(), 'Nested schemas count.' );
		self::assertSame( Sensitivity::STANDARD, $name->contained_sensitivity() );

		self::assertSame( Sensitivity::PERSONAL, $read( 'order.guests', Scope::root(), $evaluation ), 'The whole list.' );
		self::assertSame( Sensitivity::PERSONAL, $evaluation->sensitivity(), 'The evaluation maximum follows.' );

		$element = Scope::element( $guest, 0, null, $schema, Sensitivity::STANDARD );
		self::assertSame( Sensitivity::PERSONAL, $read( 'item', $element ), 'The bare item.' );
		self::assertSame( Sensitivity::PERSONAL, $read( 'item.contacts', $element ), 'A whole nested list.' );
		self::assertSame( Sensitivity::STANDARD, $read( 'item.name', $element ), 'A standard field stays standard.' );

		$inner = Scope::element( $person, 0, null, array( $name, $email ), Sensitivity::STANDARD );
		self::assertSame( Sensitivity::PERSONAL, $read( 'item.email', $inner ) );
		self::assertSame( Sensitivity::STANDARD, $read( 'item.name', $inner ) );
	}

	/**
	 * A catalog with one order-provider field, available to `wc.order.submitted`.
	 *
	 * @param FieldDefinition $field Field.
	 * @param DataValue       $value Synthetic value.
	 */
	private static function single_field_catalog( FieldDefinition $field, DataValue $value ): EngineCatalog {
		$triggers = new Registry( TriggerInterface::class );
		$triggers->register( new FakeTrigger( new TriggerDefinition( 'wc.order.submitted', 'Order submitted', 'Checkout submission; not payment.', 'woocommerce', array( 'order' ) ) ) );
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		$providers->register( new SyntheticProvider( new ProviderDefinition( 'order', 'Order', array( $field ) ), array( $field->id() => $value ) ) );
		$providers->freeze();

		$transformers = new Registry( TransformerInterface::class );
		$transformers->freeze();

		$operators = new Registry( ConditionOperatorInterface::class );
		$operators->freeze();

		return new EngineCatalog( $triggers, $providers, $transformers, $operators );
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
		$scope    = Scope::element( $items[1], 1, null, PilotCatalog::item_schema(), Sensitivity::STANDARD );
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
			'webhook_craft_item_schema_unknown'    => array( Scope::element( $element, 0, null, null, Sensitivity::STANDARD ), 'item.name' ),
			'webhook_craft_unknown_item_field'     => array( Scope::element( $element, 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD ), 'item.colour' ),
			'webhook_craft_item_not_object'        => array( Scope::element( DataValue::string( 'x' ), 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD ), 'item.name' ),
			'webhook_craft_provider_type_mismatch' => array( Scope::element( DataValue::object_of( array( 'quantity' => DataValue::string( '2' ) ) ), 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD ), 'item.quantity' ),
		);

		foreach ( $cases as $code => $case ) {
			$this->assert_fails( $code, fn () => $resolver->resolve( FieldReference::parse( $case[1] ), $case[0], $context, $this->evaluation(), $path ) );
		}

		$absent = $resolver->resolve( FieldReference::parse( 'item.sku' ), Scope::element( $element, 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD ), $context, $this->evaluation(), $path );
		self::assertTrue( $absent->value->is_missing(), 'An absent item field is missing, not null.' );
	}

	public function test_bare_item_resolves_the_typed_current_element(): void {
		$pilot    = new PilotCatalog();
		$resolver = new FieldResolver( $pilot->catalog );
		$context  = new ResolutionContext( PilotCatalog::order_event() );
		$path     = Path::root()->with( 'payload' );
		$code     = Scope::element( DataValue::string( 'DIWALI10' ), 0, ValueType::STRING, null, Sensitivity::STANDARD );

		self::assertSame( 'DIWALI10', $resolver->resolve( FieldReference::parse( 'item' ), $code, $context, $this->evaluation(), $path )->value->raw() );

		$object = Scope::element( DataValue::object_of( array( 'name' => DataValue::string( 'x' ) ) ), 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD );
		self::assertSame( ValueType::OBJECT, $resolver->resolve( FieldReference::parse( 'item' ), $object, $context, $this->evaluation(), $path )->value->type(), 'An object element is the bare item too.' );

		$cases = array(
			'webhook_craft_item_type_unknown'      => Scope::element( DataValue::string( 'x' ), 0, null, null, Sensitivity::STANDARD ),
			'webhook_craft_item_type_mismatch'     => Scope::element( DataValue::integer( 5 ), 0, ValueType::STRING, null, Sensitivity::STANDARD ),
			'webhook_craft_reference_out_of_scope' => Scope::root(),
		);

		foreach ( $cases as $expected => $scope ) {
			$this->assert_fails( $expected, fn () => $resolver->resolve( FieldReference::parse( 'item' ), $scope, $context, $this->evaluation(), $path ) );
		}

		$this->assert_fails( 'webhook_craft_item_schema_unknown', fn () => $resolver->resolve( FieldReference::parse( 'item.name' ), $code, $context, $this->evaluation(), $path ) );
	}

	public function test_elements_inherit_the_source_sensitivity(): void {
		$pilot    = new PilotCatalog();
		$resolver = new FieldResolver( $pilot->catalog );
		$context  = new ResolutionContext( PilotCatalog::order_event() );
		$path     = Path::root()->with( 'payload' );
		$element  = DataValue::object_of( array( 'name' => DataValue::string( 'Ker Sangri Pickle' ) ) );
		$personal = Scope::element( $element, 0, null, PilotCatalog::item_schema(), Sensitivity::PERSONAL );
		$standard = Scope::element( $element, 0, null, PilotCatalog::item_schema(), Sensitivity::STANDARD );

		self::assertSame( Sensitivity::PERSONAL, $resolver->resolve( FieldReference::parse( 'item' ), $personal, $context, $this->evaluation(), $path )->sensitivity );
		self::assertSame( Sensitivity::PERSONAL, $resolver->resolve( FieldReference::parse( 'item.name' ), $personal, $context, $this->evaluation(), $path )->sensitivity, 'The higher of source and field wins.' );
		self::assertSame( Sensitivity::STANDARD, $resolver->resolve( FieldReference::parse( 'item.name' ), $standard, $context, $this->evaluation(), $path )->sensitivity );
		self::assertSame( Sensitivity::STANDARD, $resolver->resolve( FieldReference::parse( 'index' ), $personal, $context, $this->evaluation(), $path )->sensitivity, 'The index is structural.' );

		$evaluation = $this->evaluation();
		$resolver->resolve( FieldReference::parse( 'item.name' ), $personal, $context, $evaluation, $path );
		self::assertSame( Sensitivity::PERSONAL, $evaluation->sensitivity() );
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
