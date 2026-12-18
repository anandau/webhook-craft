<?php
/**
 * Synthetic pilot catalog for tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Condition\CoreOperators;
use WPVibes\WebhookCraft\Engine\Transform\CoreTransformers;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;

/**
 * Builds a frozen catalog for the §16 A pilot from synthetic fixtures only.
 *
 * Providers: `event`, `order` (with billing fields and a typed line-item schema) and `post`.
 * Triggers: `wc.order.submitted` (event, order) and `wp.post.published` (event, post).
 * Transformers and operators are stubs carrying definitions; execution is checkpoint 1B.
 */
final class PilotCatalog {

	public const EVENT_ID = '0b5c1f9e-8f6a-4c1e-9d2b-3a4f5e6d7c8b';

	public const ROOT = __DIR__ . '/../..';

	/**
	 * Providers of the last built catalog, by ID.
	 *
	 * @var array<string, SyntheticProvider>
	 */
	public array $providers = array();

	/**
	 * Built catalog.
	 *
	 * @var EngineCatalog
	 */
	public EngineCatalog $catalog;

	/**
	 * The `phone.normalize` fixture double, registered when the core engine is used.
	 *
	 * @var PhoneNormalizeFixtureDouble
	 */
	public PhoneNormalizeFixtureDouble $phone;

	/**
	 * The catalog for end-to-end compilation: pilot providers and triggers, the real core
	 * transformers and operators, and the `phone.normalize` fixture double.
	 *
	 * @param array<string, DataValue> $overrides Replacement values by field ID.
	 */
	public static function runtime( array $overrides = array() ): self {
		return new self( true, $overrides, array(), null, true );
	}

	/**
	 * Builds the catalog.
	 *
	 * @param bool                             $order_supported    Whether the order provider supports events.
	 * @param array<string, DataValue>         $overrides          Replacement values by field ID.
	 * @param array<int, TransformerInterface> $extra_transformers Additional transformers.
	 * @param string|null                      $order_failure      Failure mode of the order provider (see SyntheticProvider).
	 * @param bool                             $core_engine        Register the real core transformers and operators, plus
	 *                                                             the `phone.normalize` fixture double, instead of stubs.
	 * @param bool                             $order_trigger      Register the `wc.order.submitted` trigger; false
	 *                                                             models an integration that has gone away.
	 */
	public function __construct( bool $order_supported = true, array $overrides = array(), array $extra_transformers = array(), ?string $order_failure = null, bool $core_engine = false, bool $order_trigger = true ) {
		$values      = array_merge( self::sample_values(), $overrides );
		$this->phone = new PhoneNormalizeFixtureDouble();

		$this->providers = array(
			'event' => new SyntheticProvider( self::event_definition(), self::only( $values, 'event.' ) ),
			'order' => new SyntheticProvider( self::order_definition(), self::only( $values, 'order.' ), $order_supported, $order_failure ),
			'post'  => new SyntheticProvider( self::post_definition(), array() ),
		);

		$triggers = new Registry( TriggerInterface::class );
		if ( $order_trigger ) {
			$triggers->register( new FakeTrigger( new TriggerDefinition( 'wc.order.submitted', 'Order submitted', 'Checkout submission; not payment.', 'woocommerce', array( 'event', 'order' ) ) ) );
		}
		$triggers->register( new FakeTrigger( new TriggerDefinition( 'wp.post.published', 'Post published', 'Non-publish to publish transition.', 'wordpress', array( 'event', 'post' ) ) ) );
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		foreach ( $this->providers as $provider ) {
			$providers->register( $provider );
		}
		$providers->freeze();

		$builtin      = $core_engine ? array_merge( CoreTransformers::all(), array( $this->phone ) ) : self::transformers();
		$transformers = new Registry( TransformerInterface::class );
		foreach ( array_merge( $builtin, $extra_transformers ) as $transformer ) {
			$transformers->register( $transformer );
		}
		$transformers->freeze();

		$operators = new Registry( ConditionOperatorInterface::class );
		foreach ( $core_engine ? CoreOperators::all() : self::operators() as $operator ) {
			$operators->register( $operator );
		}
		$operators->freeze();

		$this->catalog = new EngineCatalog( $triggers, $providers, $transformers, $operators );
	}

	/**
	 * An order event for the synthetic order 1042.
	 *
	 * @param string $trigger_id Trigger ID.
	 */
	public static function order_event( string $trigger_id = 'wc.order.submitted' ): EventEnvelope {
		return new EventEnvelope(
			self::EVENT_ID,
			$trigger_id,
			new DateTimeImmutable( '2026-12-16T06:00:00', new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'order', 1042 ) ),
			array(),
			null,
			null,
			true
		);
	}

	/**
	 * Reads a repository fixture.
	 *
	 * @param string $relative Path relative to the repository root.
	 * @throws LogicException When the fixture cannot be read.
	 */
	public static function fixture( string $relative ): string {
		$contents = file_get_contents( self::ROOT . '/' . $relative );
		if ( false === $contents ) {
			throw new LogicException( 'fixture_unreadable' );
		}

		return $contents;
	}

	/**
	 * Order item schema.
	 *
	 * @return list<FieldDefinition>
	 */
	public static function item_schema(): array {
		return array(
			new FieldDefinition( 'id', 'Line item ID', ValueType::INTEGER, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'product_id', 'Product ID', ValueType::INTEGER, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'variation_id', 'Variation ID', ValueType::INTEGER, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'name', 'Name', ValueType::STRING, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'quantity', 'Quantity', ValueType::INTEGER, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'sku', 'SKU', ValueType::STRING, true, Sensitivity::STANDARD ),
			new FieldDefinition( 'subtotal', 'Subtotal', ValueType::DECIMAL, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'total', 'Total', ValueType::DECIMAL, false, Sensitivity::STANDARD ),
			new FieldDefinition( 'tax', 'Tax', ValueType::DECIMAL, false, Sensitivity::STANDARD ),
		);
	}

	/**
	 * Event provider definition.
	 */
	private static function event_definition(): ProviderDefinition {
		return new ProviderDefinition(
			'event',
			'Event',
			array( new FieldDefinition( 'event.type', 'Event type', ValueType::STRING, false, Sensitivity::STANDARD ) )
		);
	}

	/**
	 * Post provider definition.
	 */
	private static function post_definition(): ProviderDefinition {
		return new ProviderDefinition(
			'post',
			'Post',
			array( new FieldDefinition( 'post.title', 'Title', ValueType::STRING, false, Sensitivity::STANDARD ) )
		);
	}

	/**
	 * Order provider definition, including billing and shipping fields (§6.2).
	 */
	private static function order_definition(): ProviderDefinition {
		$personal = Sensitivity::PERSONAL;
		$standard = Sensitivity::STANDARD;

		return new ProviderDefinition(
			'order',
			'Order',
			array(
				new FieldDefinition( 'order.id', 'Order ID', ValueType::INTEGER, false, $standard ),
				new FieldDefinition( 'order.number', 'Order number', ValueType::STRING, false, $standard ),
				new FieldDefinition( 'order.status', 'Status', ValueType::STRING, false, $standard ),
				new FieldDefinition( 'order.currency', 'Currency', ValueType::STRING, false, $standard ),
				new FieldDefinition( 'order.total', 'Total', ValueType::DECIMAL, false, $standard ),
				new FieldDefinition( 'order.payment_method', 'Payment method', ValueType::STRING, false, $standard ),
				new FieldDefinition( 'order.created_at', 'Created at', ValueType::DATETIME, false, $standard ),
				new FieldDefinition( 'order.paid_at', 'Paid at', ValueType::DATETIME, true, $standard ),
				new FieldDefinition( 'order.customer_id', 'Customer ID', ValueType::INTEGER, false, $standard ),
				new FieldDefinition( 'order.billing.full_name', 'Billing full name', ValueType::STRING, false, $personal ),
				new FieldDefinition( 'order.billing.phone', 'Billing phone', ValueType::STRING, false, $personal ),
				new FieldDefinition( 'order.billing.email', 'Billing email', ValueType::STRING, false, $personal ),
				new FieldDefinition( 'order.shipping.phone', 'Shipping phone', ValueType::STRING, true, $personal ),
				new FieldDefinition( 'order.coupons', 'Coupon codes', ValueType::LIST, false, $standard, '', null, ValueType::STRING ),
				new FieldDefinition( 'order.notes', 'Order notes (untyped list)', ValueType::LIST, false, $standard ),
				new FieldDefinition( 'order.items', 'Line items', ValueType::LIST, false, $standard, '', self::item_schema() ),
			)
		);
	}

	/**
	 * Stub transformers for the pilot flow.
	 *
	 * @return list<TransformerInterface>
	 */
	private static function transformers(): array {
		$scalars = array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL, ValueType::BOOLEAN, ValueType::DATETIME );
		$any     = array_merge( $scalars, array( ValueType::NULL, ValueType::OBJECT, ValueType::LIST ) );

		return array(
			new StubTransformer( new TransformerDefinition( 'text.trim', 'Trim', 'Trims Unicode whitespace.', 'text', array( ValueType::STRING ), array( ValueType::STRING ) ) ),
			new StubTransformer(
				new TransformerDefinition(
					'text.default',
					'Default',
					'Replaces missing or null.',
					'text',
					$any,
					$any,
					array(
						'type'       => 'object',
						'properties' => array(
							'value'             => array(),
							'when_empty_string' => array( 'type' => 'boolean' ),
						),
						'required'   => array( 'value' ),
					),
					true
				)
			),
			new StubTransformer(
				new TransformerDefinition(
					'phone.normalize',
					'Normalize phone',
					'Normalizes phone numbers.',
					'phone',
					array( ValueType::STRING ),
					array( ValueType::STRING ),
					array(
						'type'       => 'object',
						'properties' => array(
							'region' => array(
								'type'      => 'string',
								'minLength' => 2,
								'maxLength' => 2,
							),
							'format' => array(
								'type' => 'string',
								'enum' => array( 'E164', 'digits' ),
							),
						),
						'required'   => array( 'region' ),
					)
				)
			),
			new StubTransformer(
				new TransformerDefinition(
					'collection.join',
					'Join',
					'Joins scalar items.',
					'collection',
					array( ValueType::LIST ),
					array( ValueType::STRING ),
					array(
						'type'       => 'object',
						'properties' => array( 'separator' => array( 'type' => 'string' ) ),
					)
				)
			),
		);
	}

	/**
	 * Stub operators.
	 *
	 * @return list<ConditionOperatorInterface>
	 */
	private static function operators(): array {
		$scalars = array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL, ValueType::BOOLEAN, ValueType::DATETIME, ValueType::NULL );
		$any     = array_merge( $scalars, array( ValueType::OBJECT, ValueType::LIST ) );
		$list    = array( ValueType::LIST );
		$ordered = array( ValueType::INTEGER, ValueType::DECIMAL, ValueType::DATETIME );

		return array(
			new StubOperator( new OperatorDefinition( 'equals', 'Equals', $scalars, OperandRelation::SAME_TYPE, $scalars ) ),
			new StubOperator( new OperatorDefinition( 'not_equals', 'Does not equal', $scalars, OperandRelation::SAME_TYPE, $scalars ) ),
			new StubOperator( new OperatorDefinition( 'gte', 'At least', $ordered, OperandRelation::SAME_TYPE, $ordered ) ),
			new StubOperator( new OperatorDefinition( 'in', 'Is one of', $scalars, OperandRelation::ELEMENT_OF, $list ) ),
			new StubOperator( new OperatorDefinition( 'not_in', 'Is not one of', $scalars, OperandRelation::ELEMENT_OF, $list ) ),
			new StubOperator( new OperatorDefinition( 'exists', 'Exists', $any, OperandRelation::NONE ) ),
		);
	}

	/**
	 * Typed values of the synthetic order 1042 sample, keyed by field ID. Fields absent from
	 * the sample stay absent, so they resolve as missing.
	 *
	 * @return array<string, DataValue>
	 */
	private static function sample_values(): array {
		$sample = StrictJsonDecoder::for_configuration()->decode( self::fixture( 'tests/Fixtures/samples/order-1042.synthetic.json' ) );
		$fields = $sample->object_get( 'fields' );

		$types = array(
			'event.type'              => ValueType::STRING,
			'order.id'                => ValueType::INTEGER,
			'order.number'            => ValueType::STRING,
			'order.status'            => ValueType::STRING,
			'order.currency'          => ValueType::STRING,
			'order.total'             => ValueType::DECIMAL,
			'order.payment_method'    => ValueType::STRING,
			'order.created_at'        => ValueType::DATETIME,
			'order.paid_at'           => ValueType::DATETIME,
			'order.customer_id'       => ValueType::INTEGER,
			'order.billing.full_name' => ValueType::STRING,
			'order.billing.phone'     => ValueType::STRING,
			'order.billing.email'     => ValueType::STRING,
			'order.coupons'           => ValueType::LIST,
			'order.items'             => ValueType::LIST,
		);

		$values = array();
		foreach ( $types as $field_id => $type ) {
			$raw = $fields->object_get( $field_id );
			if ( $raw->is_missing() ) {
				continue;
			}

			$values[ $field_id ] = 'order.items' === $field_id ? self::typed_items( $raw ) : self::typed( $raw, $type );
		}

		return $values;
	}

	/**
	 * Types line items per the item schema.
	 *
	 * @param DataValue $items Raw list.
	 */
	private static function typed_items( DataValue $items ): DataValue {
		$typed = array();
		foreach ( $items->list_items() as $item ) {
			$entries = array();
			foreach ( self::item_schema() as $field ) {
				$raw = $item->object_get( $field->id() );
				if ( ! $raw->is_missing() ) {
					$entries[] = array( $field->id(), self::typed( $raw, $field->type() ) );
				}
			}
			$typed[] = DataValue::object_from_entries( $entries );
		}

		return DataValue::list_of( $typed );
	}

	/**
	 * Strictly types a decoded JSON scalar: decimals and datetimes come from strings.
	 *
	 * @param DataValue $raw  Decoded value.
	 * @param ValueType $type Declared type.
	 */
	private static function typed( DataValue $raw, ValueType $type ): DataValue {
		$text = $raw->raw();
		if ( ValueType::NULL === $raw->type() || ! is_string( $text ) ) {
			return $raw;
		}

		if ( ValueType::DECIMAL === $type ) {
			return DataValue::decimal( $text );
		}

		if ( ValueType::DATETIME === $type ) {
			return DataValue::datetime( $text );
		}

		return $raw;
	}

	/**
	 * Values whose field ID starts with a prefix.
	 *
	 * @param array<string, DataValue> $values Values.
	 * @param string                   $prefix Prefix.
	 * @return array<string, DataValue>
	 */
	private static function only( array $values, string $prefix ): array {
		return array_filter(
			$values,
			static fn ( string $field_id ): bool => str_starts_with( $field_id, $prefix ),
			ARRAY_FILTER_USE_KEY
		);
	}
}
