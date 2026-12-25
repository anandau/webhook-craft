<?php
/**
 * Transform chain execution.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform;

use Throwable;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\OptionSchema;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\TraceValue;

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
	 * @param EvaluationContext $context     Evaluation context.
	 * @param Sensitivity       $sensitivity Sensitivity of the input's data, for the trace.
	 * @throws EvaluationException When a step fails.
	 */
	public function apply( DataValue $value, DataValue $steps, Path $path, EvaluationContext $context, Sensitivity $sensitivity = Sensitivity::STANDARD ): DataValue {
		if ( ValueType::LIST !== $steps->type() ) {
			EvaluationException::raise( 'webhook_craft_invalid_type', $path );
		}

		foreach ( $steps->list_items() as $index => $step ) {
			$value = $this->step( $value, $step, $path->with( $index ), $context, $sensitivity );
		}

		return $value;
	}

	/**
	 * Applies one step.
	 *
	 * @param DataValue         $value   Input, possibly missing.
	 * @param DataValue         $step    Step `{id, options}`.
	 * @param Path              $path    Step location.
	 * @param EvaluationContext $context     Evaluation context.
	 * @param Sensitivity       $sensitivity Sensitivity of the input's data, for the trace.
	 * @throws EvaluationException When the step fails.
	 */
	private function step( DataValue $value, DataValue $step, Path $path, EvaluationContext $context, Sensitivity $sensitivity ): DataValue {
		$context->budget()->consume( $path );

		if ( ValueType::OBJECT !== $step->type() ) {
			EvaluationException::raise( 'webhook_craft_invalid_type', $path );
		}

		$id          = $step->object_get( 'id' );
		$id_text     = $id->is_missing() ? null : $id->raw();
		$transformer = is_string( $id_text ) ? $this->catalog->transformer( $id_text ) : null;
		if ( null === $transformer ) {
			EvaluationException::raise( 'webhook_craft_unknown_transformer', $path->with( 'id' ) );
		}

		$definition = $transformer->definition();
		$options    = $this->options( $step->object_get( 'options' ), $definition->options_schema(), $path->with( 'options' ) );

		try {
			$transformer->validate_options( $options );
		} catch ( Throwable $e ) {
			EvaluationException::raise_from( $e, 'webhook_craft_invalid_transform_options', $path->with( 'options' ) );
		}

		if ( $value->is_missing() ) {
			if ( ! $definition->accepts_missing() ) {
				$context->trace()?->record(
					$path,
					'transform.skipped',
					array(
						'id'          => $definition->id(),
						'type'        => 'missing',
						'sensitivity' => $sensitivity->value,
					)
				);

				return $value;
			}
		} elseif ( ! in_array( $value->type(), $definition->accepted_types(), true ) ) {
			EvaluationException::raise( 'webhook_craft_transform_type_mismatch', $path );
		} else {
			// Text inputs are bounded before any transformer sees them (ADR-0013 §3.5),
			// whatever type the transformer returns.
			self::check_size( $value, $path );
		}

		// Every failure is rebuilt here, at this step: the transformer's own exception (of any
		// class, including EvaluationException) keeps nothing but a stable code.
		try {
			$output = $transformer->transform( $value, $options, $context->transform_context() );
		} catch ( Throwable $e ) {
			EvaluationException::raise_from( $e, 'webhook_craft_transform_failed', $path );
		}

		if ( $output->is_missing() ? ! $definition->returns_missing() : ! in_array( $output->type(), $definition->output_types(), true ) ) {
			EvaluationException::raise( 'webhook_craft_transform_output_invalid', $path );
		}

		self::check_text( $output, $path );

		// Every string-backed scalar a step returns (text, decimals, JSON numbers, datetimes)
		// counts against the evaluation's data budget before it is kept (ADR-0014).
		$raw = $output->is_missing() ? null : $output->raw();
		if ( is_string( $raw ) ) {
			$context->budget()->charge_bytes( strlen( $raw ), $path );
		}

		// Intermediate results are recorded by type and sensitivity only, never by value
		// (ADR-0014, decision D8), except in a trace of made-up sample data, which shows each
		// step's result (ADR-0014 §5 amendment).
		$trace = $context->trace();
		if ( null !== $trace ) {
			$attributes = array(
				'id'          => $definition->id(),
				'type'        => $output->is_missing() ? 'missing' : $output->type()->value,
				'sensitivity' => $sensitivity->value,
			);
			if ( $trace->shows_values() ) {
				$attributes += TraceValue::describe( $output, $sensitivity, true );
			}
			$trace->record( $path, 'transform.applied', $attributes );
		}

		return $output;
	}

	/**
	 * Checks that a string result is valid UTF-8 and within the body size limit, whatever
	 * transformer produced it.
	 *
	 * @param DataValue $output Step output.
	 * @param Path      $path   Step location.
	 * @throws EvaluationException When the text is invalid or too large.
	 */
	private static function check_text( DataValue $output, Path $path ): void {
		if ( $output->is_missing() ) {
			return;
		}

		$text = $output->raw();
		if ( ValueType::STRING !== $output->type() || ! is_string( $text ) ) {
			return;
		}

		self::check_size( $output, $path );

		if ( 1 !== preg_match( '//u', $text ) ) {
			EvaluationException::raise( 'webhook_craft_invalid_utf8', $path );
		}
	}

	/**
	 * Checks that a present string is within the body size limit.
	 *
	 * @param DataValue $value Step input or output, possibly missing.
	 * @param Path      $path  Step location.
	 * @throws EvaluationException When the text is too large.
	 */
	private static function check_size( DataValue $value, Path $path ): void {
		if ( $value->is_missing() || ValueType::STRING !== $value->type() ) {
			return;
		}

		$text = $value->raw();
		if ( is_string( $text ) && strlen( $text ) > FlowSchema::MAX_BODY_BYTES ) {
			EvaluationException::raise( 'webhook_craft_value_too_large', $path );
		}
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
			EvaluationException::raise( 'webhook_craft_invalid_type', $path );
		}

		$errors = OptionSchema::validate( $schema, $value, $path, 1 );
		if ( array() !== $errors ) {
			EvaluationException::raise( $errors[0]->code, $path );
		}

		$options = array();
		foreach ( $value->object_entries() as $entry ) {
			$options[ $entry[0] ] = $entry[1];
		}

		return $options;
	}
}
