<?php
/**
 * Flow compiler.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Payload;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Data\FieldResolver;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Validation\FlowValidator;

/**
 * Compiles a flow definition against one event: conditions first, then the payload
 * (ARCHITECTURE.md §6.3, §7, §9; ADR-0014). Preview and live execution use this same
 * compiler.
 *
 * - The definition is validated against the current catalog first; an invalid definition is
 *   `webhook_craft_definition_invalid` and nothing is resolved.
 * - The event must belong to the flow's trigger (`webhook_craft_trigger_mismatch`).
 * - `conditions: null` matches every event. Unmatched conditions compile no payload, so its
 *   fields are never resolved.
 * - Root fields are resolved through one resolver, memoized per event, so several flows
 *   compiled for the same event share their reads.
 * - Query values are compiled after the payload, in order (the request planner encodes them).
 * - Errors are EvaluationExceptions: a stable code and a JSON Pointer, never values. No
 *   partial payload is returned.
 */
final class FlowCompiler {

	/**
	 * Validator.
	 *
	 * @var FlowValidator
	 */
	private readonly FlowValidator $validator;

	/**
	 * Resolver shared by every compilation, with its per-event memo.
	 *
	 * @var FieldResolver
	 */
	private readonly FieldResolver $resolver;

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
		$this->validator = new FlowValidator( $catalog );
		$this->resolver  = new FieldResolver( $catalog );
	}

	/**
	 * Compiles a flow for an event.
	 *
	 * @param DataValue         $definition Flow definition.
	 * @param ResolutionContext $resolution Event-wide resolution context.
	 * @param EvaluationContext $context    Evaluation context; one per compilation.
	 * @throws EvaluationException When the definition is invalid or evaluation fails.
	 */
	public function compile( DataValue $definition, ResolutionContext $resolution, EvaluationContext $context ): CompilationResult {
		$root = Path::root();

		if ( ! $this->validator->validate( $definition )->is_valid() ) {
			EvaluationException::raise( 'webhook_craft_definition_invalid', $root );
		}

		$trigger_id = $definition->object_get( 'trigger' )->object_get( 'id' );
		if ( $trigger_id->is_missing() || $resolution->event->trigger_id !== $trigger_id->raw() ) {
			EvaluationException::raise( 'webhook_craft_trigger_mismatch', $root->with( 'trigger' )->with( 'id' ) );
		}

		$nodes = new NodeCompiler( $this->catalog, $this->resolver, $resolution, $context, self::flow_policy( $definition ) );

		$conditions = $definition->object_get( 'conditions' );
		$matched    = ValueType::NULL === $conditions->type() || $nodes->condition( $conditions, $root->with( 'conditions' ) );

		$context->trace()?->record( $root->with( 'conditions' ), 'conditions.evaluated', array( 'matched' => $matched ) );

		if ( ! $matched ) {
			return CompilationResult::not_matched();
		}

		$payload     = $nodes->payload( $definition->object_get( 'payload' ), $root->with( 'payload' ) );
		$sensitivity = $payload->sensitivity;

		// Query values are nodes in the root scope, compiled with the same resolver and budget.
		$query      = array();
		$parameters = $definition->object_get( 'destination' )->object_get( 'query' );
		foreach ( $parameters->is_missing() ? array() : $parameters->list_items() as $index => $parameter ) {
			$path  = $root->with( 'destination' )->with( 'query' )->with( $index )->with( 'value' );
			$value = $nodes->payload( $parameter->object_get( 'value' ), $path );
			$key   = $parameter->object_get( 'key' )->raw();

			$query[] = array( is_string( $key ) ? $key : '', $value->value );
			if ( Sensitivity::PERSONAL === $value->sensitivity ) {
				$sensitivity = Sensitivity::PERSONAL;
			}
		}

		return CompilationResult::matched( $payload->value, $sensitivity, $query );
	}

	/**
	 * The validated flow-wide missing-value policy.
	 *
	 * @param DataValue $definition Valid definition.
	 */
	private static function flow_policy( DataValue $definition ): string {
		$policy = $definition->object_get( 'delivery' )->object_get( 'missing_value_policy' );

		return ! $policy->is_missing() && 'null' === $policy->raw() ? 'null' : 'error';
	}
}
