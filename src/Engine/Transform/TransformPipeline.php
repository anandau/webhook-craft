<?php
/**
 * Transform chain execution.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform;

use Exception;
use Throwable;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OptionSchema;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;

/**
 * Runs a node's `transforms` chain (ARCHITECTURE.md §8, docs/PHASE_1_PLAN.md).
 *
 * - Options are checked again at execution: the definition's option schema, then the
 *   transformer's own rules.
 * - A missing value skips every step that does not accept missing, so it reaches the end of
 *   the chain (and the node's missing-value policy) or a step such as `text.default`.
 * - Inputs are checked against the accepted types; null is a type error unless accepted.
 *   Nothing is coerced.
 * - Outputs are checked against the declared output types. Missing is only a valid output for
 *   transformers that declare `returns_missing`.
 * - Errors are stable codes at `<node>/transforms/<index>`. A transformer's exception message
 *   is used only when it is a `webhook_craft_*` code; anything else becomes a generic code.
 * - Each step consumes one operation of the shared evaluation budget.
 */
final class TransformPipeline {

	private const ERROR_CODE_PATTERN = '/^webhook_craft_[a-z0-9_]+\z/';

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
	}

	/**
	 * Applies a validated transform chain.
	 *
	 * @param DataValue         $value   Input, possibly missing.
	 * @param DataValue         $steps   The node's `transforms` list.
	 * @param Path              $path    Location of the `transforms` member.
	 * @param EvaluationContext $context Evaluation context.
	 * @throws EvaluationException When a step fails.
	 */
	public function apply( DataValue $value, DataValue $steps, Path $path, EvaluationContext $context ): DataValue {
		if ( ValueType::LIST !== $steps->type() ) {
			throw new EvaluationException( 'webhook_craft_invalid_type', $path );
		}

		foreach ( $steps->list_items() as $index => $step ) {
			$value = $this->step( $value, $step, $path->with( $index ), $context );
		}

		return $value;
	}

	/**
	 * Applies one step.
	 *
	 * @param DataValue         $value   Input, possibly missing.
	 * @param DataValue         $step    Step `{id, options}`.
	 * @param Path              $path    Step location.
	 * @param EvaluationContext $context Evaluation context.
	 * @throws EvaluationException When the step fails.
	 */
	private function step( DataValue $value, DataValue $step, Path $path, EvaluationContext $context ): DataValue {
		$context->budget()->consume( $path );

		if ( ValueType::OBJECT !== $step->type() ) {
			throw new EvaluationException( 'webhook_craft_invalid_type', $path );
		}

		$id          = $step->object_get( 'id' );
		$id_text     = $id->is_missing() ? null : $id->raw();
		$transformer = is_string( $id_text ) ? $this->catalog->transformer( $id_text ) : null;
		if ( null === $transformer ) {
			throw new EvaluationException( 'webhook_craft_unknown_transformer', $path->with( 'id' ) );
		}

		$definition = $transformer->definition();
		$options    = $this->options( $step->object_get( 'options' ), $definition->options_schema(), $path->with( 'options' ) );

		try {
			$transformer->validate_options( $options );
		} catch ( Exception $e ) {
			throw new EvaluationException( self::code( $e, 'webhook_craft_invalid_transform_options' ), $path->with( 'options' ) );
		} catch ( Throwable ) {
			throw new EvaluationException( 'webhook_craft_invalid_transform_options', $path->with( 'options' ) );
		}

		if ( $value->is_missing() ) {
			if ( ! $definition->accepts_missing() ) {
				return $value;
			}
		} elseif ( ! in_array( $value->type(), $definition->accepted_types(), true ) ) {
			throw new EvaluationException( 'webhook_craft_transform_type_mismatch', $path );
		}

		try {
			$output = $transformer->transform( $value, $options, $context->transform_context() );
		} catch ( EvaluationException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			throw new EvaluationException( self::code( $e, 'webhook_craft_transform_failed' ), $path );
		} catch ( Throwable ) {
			throw new EvaluationException( 'webhook_craft_transform_failed', $path );
		}

		if ( $output->is_missing() ? ! $definition->returns_missing() : ! in_array( $output->type(), $definition->output_types(), true ) ) {
			throw new EvaluationException( 'webhook_craft_transform_output_invalid', $path );
		}

		return $output;
	}

	/**
	 * Checks a step's options against the schema and returns them by key.
	 *
	 * @param DataValue            $value  `options` member, or missing.
	 * @param array<string, mixed> $schema Options schema.
	 * @param Path                 $path   Location of `options`.
	 * @return array<string, DataValue>
	 * @throws EvaluationException When the options are invalid.
	 */
	private function options( DataValue $value, array $schema, Path $path ): array {
		if ( $value->is_missing() ) {
			$value = DataValue::object_of( array() );
		}

		if ( ValueType::OBJECT !== $value->type() ) {
			throw new EvaluationException( 'webhook_craft_invalid_type', $path );
		}

		$errors = OptionSchema::validate( $schema, $value, $path, 1 );
		if ( array() !== $errors ) {
			throw new EvaluationException( $errors[0]->code, $path );
		}

		$options = array();
		foreach ( $value->object_entries() as $entry ) {
			$options[ $entry[0] ] = $entry[1];
		}

		return $options;
	}

	/**
	 * A safe error code from an exception.
	 *
	 * @param Exception $e        Exception.
	 * @param string    $fallback Code when the message is not a stable code.
	 */
	private static function code( Exception $e, string $fallback ): string {
		return 1 === preg_match( self::ERROR_CODE_PATTERN, $e->getMessage() ) ? $e->getMessage() : $fallback;
	}
}
