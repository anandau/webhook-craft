<?php
/**
 * Field resolver.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Data;

use Throwable;
use WeakMap;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;

/**
 * Resolves field references through the provider registry (ARCHITECTURE.md §6.3, ADR-0012).
 *
 * - Root fields are resolved once per event. The memo is private to this resolver and keyed
 *   by the ResolutionContext, so providers cannot read or poison it. A fresh value is checked
 *   in full against its declaration before it is memoized, so a rejected value is never
 *   cached and the next read asks the provider again. Memoized values are immutable and are
 *   re-checked against the declared type and nullability on every read.
 * - The full check covers the whole declared structure: list elements against the declared
 *   element type (never null), and declared members present in object elements, recursively.
 *   Absent members stay absent; undeclared members are left alone. The walk is bounded by
 *   FlowSchema::MAX_JSON_VALUES.
 * - Provider callbacks (`supports()`, `resolve()`) run inside an error boundary: any
 *   Throwable becomes `webhook_craft_provider_failed`. The provider's message and exception
 *   are discarded, never chained, so no provider text reaches errors or logs.
 * - Sensitivity: a whole value is as sensitive as the most sensitive field it may contain.
 *   Root reads use the field's contained sensitivity; the bare `item` takes the source's
 *   sensitivity raised by every declared element field; `item.<field>` takes the higher of the
 *   source's and the field's contained sensitivity; `index` is structural and standard.
 * - `item`, `item.*` and `index` are read from the innermost element scope.
 * - Missing stays missing; null, false, zero and empty values are returned unchanged.
 */
final class FieldResolver {

	/**
	 * Per-event memo: resolved values and provider availability by event context.
	 *
	 * @var WeakMap<ResolutionContext, array{values: array<string, DataValue>, supports: array<string, bool>}>
	 */
	private WeakMap $memo;

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
		$this->memo = new WeakMap();
	}

	/**
	 * Resolves a reference.
	 *
	 * @param FieldReference    $reference  Reference.
	 * @param Scope             $scope      Current scope.
	 * @param ResolutionContext $resolution Event-wide resolution context.
	 * @param EvaluationContext $evaluation Evaluation context.
	 * @param Path              $path       Location of the referencing node.
	 * @throws EvaluationException When the reference cannot be resolved.
	 */
	public function resolve(
		FieldReference $reference,
		Scope $scope,
		ResolutionContext $resolution,
		EvaluationContext $evaluation,
		Path $path
	): ResolvedValue {
		$evaluation->budget()->consume( $path );

		if ( FieldReference::ROOT === $reference->kind ) {
			$resolved = $this->resolve_root( $reference->field_id, $resolution, $path );
		} elseif ( ! $scope->is_element() ) {
			throw new EvaluationException( 'webhook_craft_reference_out_of_scope', $path );
		} elseif ( FieldReference::ELEMENT === $reference->kind ) {
			$resolved = self::resolve_element( $scope, $path );
		} elseif ( FieldReference::ITEM === $reference->kind ) {
			$resolved = self::resolve_item( $reference->field_id, $scope, $path );
		} else {
			$resolved = new ResolvedValue( DataValue::integer( $scope->index() ), Sensitivity::STANDARD );
		}

		$evaluation->note_sensitivity( $resolved->sensitivity );

		$trace = $evaluation->trace();
		if ( null !== $trace ) {
			$trace->record(
				$path,
				'field.resolved',
				array(
					'kind'    => $reference->kind,
					'missing' => $resolved->value->is_missing(),
				)
			);
		}

		return $resolved;
	}

	/**
	 * Number of root fields memoized for an event.
	 *
	 * @param ResolutionContext $resolution Event context.
	 */
	public function memoized_count( ResolutionContext $resolution ): int {
		return isset( $this->memo[ $resolution ] ) ? count( $this->memo[ $resolution ]['values'] ) : 0;
	}

	/**
	 * Resolves a root field, memoized per event.
	 *
	 * @param string            $field_id   Field ID.
	 * @param ResolutionContext $resolution Resolution context.
	 * @param Path              $path       Location.
	 * @throws EvaluationException When unknown, unavailable, failing or mistyped.
	 */
	private function resolve_root( string $field_id, ResolutionContext $resolution, Path $path ): ResolvedValue {
		$field    = $this->catalog->fields()->field( $field_id );
		$provider = $this->catalog->fields()->provider( $field_id );

		if ( null === $field || null === $provider ) {
			throw new EvaluationException( 'webhook_craft_unknown_field', $path );
		}

		$trigger = $this->catalog->trigger( $resolution->event->trigger_id );
		if ( null === $trigger ) {
			throw new EvaluationException( 'webhook_craft_unknown_trigger', $path );
		}

		$provider_id = $provider->definition()->id();
		if ( ! in_array( $provider_id, $trigger->provider_ids(), true ) ) {
			throw new EvaluationException( 'webhook_craft_field_not_available_for_trigger', $path );
		}

		$memo = $this->memo[ $resolution ] ?? array(
			'values'   => array(),
			'supports' => array(),
		);

		if ( ! isset( $memo['supports'][ $provider_id ] ) ) {
			$memo['supports'][ $provider_id ] = self::provider_supports( $provider, $resolution, $path );
			$this->memo[ $resolution ]        = $memo;
		}

		if ( ! $memo['supports'][ $provider_id ] ) {
			throw new EvaluationException( 'webhook_craft_provider_unavailable', $path );
		}

		$value = $memo['values'][ $field_id ] ?? null;
		if ( null === $value ) {
			$value = self::provider_value( $provider, $field_id, $resolution, $path );

			// Validated before it is memoized: a rejected value is never cached.
			self::assert_declared_structure( $value, $field, $path );

			$memo['values'][ $field_id ] = $value;
			$this->memo[ $resolution ]   = $memo;
		} else {
			// Memoized values passed the full check and are immutable; the declaration is
			// still re-checked on every read.
			self::assert_declared_type( $value, $field, $path );
		}

		return new ResolvedValue( $value, $field->contained_sensitivity() );
	}

	/**
	 * Calls `supports()` inside the error boundary.
	 *
	 * @param DataProviderInterface $provider   Provider.
	 * @param ResolutionContext     $resolution Context.
	 * @param Path                  $path       Location.
	 * @throws EvaluationException When the provider throws.
	 */
	private static function provider_supports( DataProviderInterface $provider, ResolutionContext $resolution, Path $path ): bool {
		try {
			return $provider->supports( $resolution->event );
		} catch ( Throwable ) {
			// The provider's exception is deliberately discarded: no message or chain is kept.
			throw new EvaluationException( 'webhook_craft_provider_failed', $path );
		}
	}

	/**
	 * Calls `resolve()` inside the error boundary.
	 *
	 * @param DataProviderInterface $provider   Provider.
	 * @param string                $field_id   Field ID.
	 * @param ResolutionContext     $resolution Context.
	 * @param Path                  $path       Location.
	 * @throws EvaluationException When the provider throws, including TypeError.
	 */
	private static function provider_value( DataProviderInterface $provider, string $field_id, ResolutionContext $resolution, Path $path ): DataValue {
		try {
			return $provider->resolve( $field_id, $resolution );
		} catch ( Throwable ) {
			// The provider's exception is deliberately discarded: no message or chain is kept.
			throw new EvaluationException( 'webhook_craft_provider_failed', $path );
		}
	}

	/**
	 * Resolves the bare `item`: the current element, checked against the declared element type.
	 *
	 * @param Scope $scope Element scope.
	 * @param Path  $path  Location.
	 * @throws EvaluationException When the element type is unknown or does not match.
	 */
	private static function resolve_element( Scope $scope, Path $path ): ResolvedValue {
		$type = $scope->item_type();
		if ( null === $type ) {
			throw new EvaluationException( 'webhook_craft_item_type_unknown', $path );
		}

		$item = $scope->item();
		if ( $item->is_missing() || $item->type() !== $type ) {
			throw new EvaluationException( 'webhook_craft_item_type_mismatch', $path );
		}

		$budget = FlowSchema::MAX_JSON_VALUES;
		self::assert_members( $item, $scope->item_schema(), $path, $budget );

		return new ResolvedValue( $item, FieldDefinition::highest_sensitivity( $scope->sensitivity(), $scope->item_schema() ) );
	}

	/**
	 * Resolves a declared field of the current object element.
	 *
	 * @param string $field_id Item field ID.
	 * @param Scope  $scope    Element scope.
	 * @param Path   $path     Location.
	 * @throws EvaluationException When undeclared or mistyped.
	 */
	private static function resolve_item( string $field_id, Scope $scope, Path $path ): ResolvedValue {
		if ( ! $scope->has_item_schema() ) {
			throw new EvaluationException( 'webhook_craft_item_schema_unknown', $path );
		}

		$field = $scope->item_field( $field_id );
		if ( null === $field ) {
			throw new EvaluationException( 'webhook_craft_unknown_item_field', $path );
		}

		$item = $scope->item();
		if ( $item->is_missing() || ValueType::OBJECT !== $item->type() ) {
			throw new EvaluationException( 'webhook_craft_item_not_object', $path );
		}

		$value = $item->object_get( $field_id );
		self::assert_declared_structure( $value, $field, $path );

		return new ResolvedValue( $value, Sensitivity::highest( $scope->sensitivity(), $field->contained_sensitivity() ) );
	}

	/**
	 * Checks a value and its whole declared structure against its declaration.
	 *
	 * @param DataValue       $value Value.
	 * @param FieldDefinition $field Declaration.
	 * @param Path            $path  Location.
	 * @throws EvaluationException When any declared part is null where not allowed, mistyped, or the value is too large to check.
	 */
	private static function assert_declared_structure( DataValue $value, FieldDefinition $field, Path $path ): void {
		$budget = FlowSchema::MAX_JSON_VALUES;
		self::assert_field( $value, $field, $path, $budget );
	}

	/**
	 * Recursive step of assert_declared_structure().
	 *
	 * @param DataValue       $value  Value.
	 * @param FieldDefinition $field  Declaration.
	 * @param Path            $path   Location.
	 * @param int             $budget Remaining values that may be visited.
	 * @throws EvaluationException When invalid or too large.
	 */
	private static function assert_field( DataValue $value, FieldDefinition $field, Path $path, int &$budget ): void {
		self::assert_declared_type( $value, $field, $path );

		$element_type = $field->item_type();
		if ( null === $element_type || $value->is_missing() || ValueType::LIST !== $value->type() ) {
			return;
		}

		foreach ( $value->list_items() as $element ) {
			self::spend( $budget, $path );

			if ( ValueType::NULL === $element->type() ) {
				throw new EvaluationException( 'webhook_craft_provider_null_not_allowed', $path );
			}

			if ( $element->type() !== $element_type ) {
				throw new EvaluationException( 'webhook_craft_provider_type_mismatch', $path );
			}

			self::assert_members( $element, $field->item_schema(), $path, $budget );
		}
	}

	/**
	 * Checks the declared members present in an object element. Absent members stay absent
	 * and undeclared members are not inspected.
	 *
	 * @param DataValue                  $element Element (an object when a schema is given).
	 * @param list<FieldDefinition>|null $schema  Declared element fields, or null.
	 * @param Path                       $path    Location.
	 * @param int                        $budget  Remaining values that may be visited.
	 * @throws EvaluationException When a member is invalid or the value is too large.
	 */
	private static function assert_members( DataValue $element, ?array $schema, Path $path, int &$budget ): void {
		if ( null === $schema ) {
			return;
		}

		foreach ( $schema as $member ) {
			$value = $element->object_get( $member->id() );
			if ( $value->is_missing() ) {
				continue;
			}

			self::spend( $budget, $path );
			self::assert_field( $value, $member, $path, $budget );
		}
	}

	/**
	 * Spends one unit of the structural check budget.
	 *
	 * @param int  $budget Remaining values.
	 * @param Path $path   Location.
	 * @throws EvaluationException When exhausted.
	 */
	private static function spend( int &$budget, Path $path ): void {
		--$budget;
		if ( $budget < 0 ) {
			throw new EvaluationException( 'webhook_craft_provider_value_too_large', $path );
		}
	}

	/**
	 * Checks a value's own type against its declaration. Missing is always allowed.
	 *
	 * @param DataValue       $value Value.
	 * @param FieldDefinition $field Declaration.
	 * @param Path            $path  Location.
	 * @throws EvaluationException When null is not allowed or the type differs.
	 */
	private static function assert_declared_type( DataValue $value, FieldDefinition $field, Path $path ): void {
		if ( $value->is_missing() ) {
			return;
		}

		if ( ValueType::NULL === $value->type() ) {
			if ( ! $field->is_nullable() ) {
				throw new EvaluationException( 'webhook_craft_provider_null_not_allowed', $path );
			}

			return;
		}

		if ( $value->type() !== $field->type() ) {
			throw new EvaluationException( 'webhook_craft_provider_type_mismatch', $path );
		}
	}
}
