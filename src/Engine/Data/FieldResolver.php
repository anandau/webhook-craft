<?php
/**
 * Field resolver.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Data;

use Exception;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;

/**
 * Resolves field references through the provider registry (ARCHITECTURE.md §6.3).
 *
 * Root fields are resolved once per event and memoized in the ResolutionContext; provider
 * results are checked against the declared type and nullability. `item.*` and `index` are
 * read from the current element scope. Missing stays missing; null, false, zero and empty
 * values are returned unchanged. Every resolution consumes one budget operation and records
 * the field's sensitivity.
 */
final class FieldResolver {

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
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
		} elseif ( FieldReference::ITEM === $reference->kind ) {
			$resolved = $this->resolve_item( $reference->field_id, $scope, $path );
		} else {
			if ( ! $scope->is_element() ) {
				throw new EvaluationException( 'webhook_craft_reference_out_of_scope', $path );
			}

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
	 * Resolves a root field, memoized per event.
	 *
	 * @param string            $field_id   Field ID.
	 * @param ResolutionContext $resolution Resolution context.
	 * @param Path              $path       Location.
	 * @throws EvaluationException When unknown, unavailable or mistyped.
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

		if ( ! in_array( $provider->definition()->id(), $trigger->provider_ids(), true ) ) {
			throw new EvaluationException( 'webhook_craft_field_not_available_for_trigger', $path );
		}

		$value = $resolution->remembered( $field_id );

		if ( null === $value ) {
			if ( ! $provider->supports( $resolution->event ) ) {
				throw new EvaluationException( 'webhook_craft_provider_unavailable', $path );
			}

			try {
				$value = $provider->resolve( $field_id, $resolution );
			} catch ( Exception $e ) {
				// Provider errors are mapped to one safe code; the cause stays attached for diagnostics.
				throw new EvaluationException( 'webhook_craft_provider_failed', $path, $e );
			}

			self::assert_declared_type( $value, $field, $path );
			$resolution->remember( $field_id, $value );
		}

		return new ResolvedValue( $value, $field->sensitivity() );
	}

	/**
	 * Resolves a field of the current element.
	 *
	 * @param string $field_id Item field ID.
	 * @param Scope  $scope    Scope.
	 * @param Path   $path     Location.
	 * @throws EvaluationException When out of scope, undeclared or mistyped.
	 */
	private function resolve_item( string $field_id, Scope $scope, Path $path ): ResolvedValue {
		if ( ! $scope->is_element() ) {
			throw new EvaluationException( 'webhook_craft_reference_out_of_scope', $path );
		}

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
		self::assert_declared_type( $value, $field, $path );

		return new ResolvedValue( $value, $field->sensitivity() );
	}

	/**
	 * Checks a provider value against its declaration. Missing is always allowed.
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
