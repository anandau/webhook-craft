<?php
/**
 * Node compiler.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Payload;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Condition\ConditionEvaluator;
use WPVibes\WebhookCraft\Engine\Data\FieldReference;
use WPVibes\WebhookCraft\Engine\Data\FieldResolver;
use WPVibes\WebhookCraft\Engine\Data\Scope;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\TraceValue;
use WPVibes\WebhookCraft\Engine\Transform\TransformPipeline;

/**
 * Evaluates validated payload and operand nodes for one event (ARCHITECTURE.md §7.2,
 * ADR-0014).
 *
 * Each node is evaluated in three stages, matching the validator's type inference:
 *
 * 1. Its own value: `literal` (exact, never interpolated), `field` (typed resolver result),
 *    `template`, `object` (ordered entries, `{}` when empty), `array` (`[]` when empty), `map`
 *    (the body once per source element) or `filter` (matching source elements, in order).
 * 2. Its `transforms`, in order (a missing value skips steps that do not accept it).
 * 3. Its missing-value policy, when the value is still missing: `error`
 *    (`webhook_craft_value_missing`), `null`, `omit` (the object entry is left out) or
 *    `default` (`default_value`). A node without `on_missing` inherits the flow-wide policy,
 *    except a condition operand (decision D7): a missing operand reaches the operator, which
 *    makes the rule false, unless the operand sets `on_missing` itself.
 *
 * Every node consumes one operation and one level of depth from the shared budget. Map and
 * filter check the 500-element limit before iterating; nested iteration shares the budget.
 * Array items never shift: `omit` exists only for object entries.
 */
final class NodeCompiler {

	/**
	 * Transform pipeline.
	 *
	 * @var TransformPipeline
	 */
	private readonly TransformPipeline $pipeline;

	/**
	 * Condition evaluator, for filter conditions.
	 *
	 * @var ConditionEvaluator
	 */
	private readonly ConditionEvaluator $conditions;

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog     $catalog     Catalog.
	 * @param FieldResolver     $resolver    Resolver; shares its per-event memo across flows.
	 * @param ResolutionContext $resolution  Event-wide resolution context.
	 * @param EvaluationContext $context     Evaluation context.
	 * @param string            $flow_policy Flow-wide missing-value policy, `error` or `null`.
	 */
	public function __construct(
		private readonly EngineCatalog $catalog,
		private readonly FieldResolver $resolver,
		private readonly ResolutionContext $resolution,
		private readonly EvaluationContext $context,
		private readonly string $flow_policy
	) {
		$this->pipeline   = new TransformPipeline( $catalog );
		$this->conditions = new ConditionEvaluator( $catalog );
	}

	/**
	 * Evaluates the root payload node.
	 *
	 * @param DataValue $node Payload node.
	 * @param Path      $path Location.
	 * @throws EvaluationException When evaluation fails.
	 */
	public function payload( DataValue $node, Path $path ): NodeResult {
		return $this->present( $node, $path, Scope::root(), false );
	}

	/**
	 * Evaluates a condition group at the root scope.
	 *
	 * @param DataValue $group Group.
	 * @param Path      $path  Location.
	 * @throws EvaluationException When evaluation fails.
	 */
	public function condition( DataValue $group, Path $path ): bool {
		// Flow conditions decide whether a payload exists, not what it contains.
		$ignored = Sensitivity::STANDARD;

		return $this->conditions->evaluate( $group, $path, $this->operands( Scope::root(), $ignored ), $this->context );
	}

	/**
	 * Evaluates a node that cannot be omitted.
	 *
	 * @param DataValue $node    Node.
	 * @param Path      $path    Location.
	 * @param Scope     $scope   Scope.
	 * @param bool      $operand Whether the node is a condition operand.
	 * @throws EvaluationException When evaluation fails.
	 */
	private function present( DataValue $node, Path $path, Scope $scope, bool $operand ): NodeResult {
		$result = $this->evaluate( $node, $path, $scope, false, $operand );
		if ( null === $result ) {
			// Only object entries can be omitted; the validator rejects `omit` elsewhere.
			EvaluationException::raise( 'webhook_craft_omit_outside_object_entry', $path->with( 'on_missing' ) );
		}

		return $result;
	}

	/**
	 * Evaluates one node.
	 *
	 * @param DataValue $node         Node.
	 * @param Path      $path         Location.
	 * @param Scope     $scope        Scope.
	 * @param bool      $object_entry Whether the node is the value of an object entry.
	 * @param bool      $operand      Whether the node is a condition operand.
	 * @return NodeResult|null Null when the object entry is omitted.
	 * @throws EvaluationException When evaluation fails.
	 */
	private function evaluate( DataValue $node, Path $path, Scope $scope, bool $object_entry, bool $operand ): ?NodeResult {
		$budget = $this->context->budget();
		$budget->consume( $path );
		$budget->enter( $path );

		try {
			if ( ValueType::OBJECT !== $node->type() ) {
				EvaluationException::raise( 'webhook_craft_invalid_type', $path );
			}

			$kind   = self::text_member( $node, 'kind', $path );
			$result = match ( $kind ) {
				'literal'  => new NodeResult( self::member( $node, 'value', $path ) ),
				'field'    => $this->field( self::text_member( $node, 'ref', $path ), $path->with( 'ref' ), $scope ),
				'template' => $this->template( self::text_member( $node, 'template', $path ), $path->with( 'template' ), $scope ),
				'object'   => $this->object( self::member( $node, 'entries', $path ), $path->with( 'entries' ), $scope ),
				'array'    => $this->array( self::member( $node, 'items', $path ), $path->with( 'items' ), $scope ),
				'map'      => $this->map( $node, $path, $scope ),
				'filter'   => $this->filter( $node, $path, $scope ),
				default    => EvaluationException::raise( 'webhook_craft_unknown_node_kind', $path->with( 'kind' ) ),
			};

			$transforms = $node->object_get( 'transforms' );
			if ( ! $transforms->is_missing() && array() !== self::items( $transforms, $path->with( 'transforms' ) ) ) {
				// Any executed step drops the declared element type and schema (ADR-0012); an
				// empty chain keeps them, as the validator infers. Sensitivity is kept.
				$output = $this->pipeline->apply( $result->value, $transforms, $path->with( 'transforms' ), $this->context, $result->sensitivity );
				$result = new NodeResult( $output, $result->sensitivity );
			}

			$final = $this->missing_policy( $node, $path, $result, $object_entry, $operand );

			if ( null === $final ) {
				$this->trace(
					$path,
					$scope,
					'node.evaluated',
					null,
					array(
						'kind'        => $kind,
						'type'        => 'omitted',
						'sensitivity' => $result->sensitivity->value,
					)
				);

				return null;
			}

			$this->trace( $path, $scope, 'node.evaluated', $final, array( 'kind' => $kind ) );

			return $final;
		} finally {
			$budget->leave();
		}
	}

	/**
	 * Resolves a field node.
	 *
	 * @param string $text  Reference text.
	 * @param Path   $path  Location of `ref`.
	 * @param Scope  $scope Scope.
	 * @throws EvaluationException When the reference cannot be resolved.
	 */
	private function field( string $text, Path $path, Scope $scope ): NodeResult {
		$reference = self::reference( $text, $path );
		$resolved  = $this->resolver->resolve( $reference, $scope, $this->resolution, $this->context, $path );

		$declaration = match ( $reference->kind ) {
			FieldReference::ROOT => $this->catalog->fields()->field( $reference->field_id ),
			FieldReference::ITEM => $scope->item_field( $reference->field_id ),
			default              => null,
		};

		return new NodeResult( $resolved->value, $resolved->sensitivity, $declaration?->item_type(), $declaration?->item_schema() );
	}

	/**
	 * Renders a template node.
	 *
	 * @param string $template Template text.
	 * @param Path   $path     Location of `template`.
	 * @param Scope  $scope    Scope.
	 * @throws EvaluationException When the template cannot be rendered.
	 */
	private function template( string $template, Path $path, Scope $scope ): NodeResult {
		$sensitivity = Sensitivity::STANDARD;

		$value = TemplateInterpolator::render(
			$template,
			function ( string $text, Path $token_path ) use ( $scope, &$sensitivity ): DataValue {
				$resolved    = $this->resolver->resolve( self::reference( $text, $token_path ), $scope, $this->resolution, $this->context, $token_path );
				$sensitivity = Sensitivity::highest( $sensitivity, $resolved->sensitivity );

				return $resolved->value;
			},
			$path
		);

		// New text counts against the evaluation's data budget before it is kept (ADR-0014).
		$raw = $value->is_missing() ? null : $value->raw();
		if ( is_string( $raw ) ) {
			$this->context->budget()->charge_bytes( strlen( $raw ), $path );
		}

		return new NodeResult( $value, $sensitivity );
	}

	/**
	 * Builds an object node from its ordered entries; omitted entries are left out.
	 *
	 * @param DataValue $entries Entries member.
	 * @param Path      $path    Location of `entries`.
	 * @param Scope     $scope   Scope.
	 * @throws EvaluationException When an entry fails.
	 */
	private function object( DataValue $entries, Path $path, Scope $scope ): NodeResult {
		$built       = array();
		$sensitivity = Sensitivity::STANDARD;

		foreach ( self::items( $entries, $path ) as $index => $entry ) {
			$entry_path = $path->with( $index );
			if ( ValueType::OBJECT !== $entry->type() ) {
				EvaluationException::raise( 'webhook_craft_invalid_type', $entry_path );
			}

			$key   = self::text_member( $entry, 'key', $entry_path );
			$value = $this->evaluate( self::member( $entry, 'value', $entry_path ), $entry_path->with( 'value' ), $scope, true, false );
			if ( null === $value ) {
				continue;
			}

			$built[]     = array( $key, $value->value );
			$sensitivity = Sensitivity::highest( $sensitivity, $value->sensitivity );
		}

		return new NodeResult( self::object_value( $built, $path ), $sensitivity );
	}

	/**
	 * Builds an array node; every item is present, so indexes never shift.
	 *
	 * @param DataValue $items Items member.
	 * @param Path      $path  Location of `items`.
	 * @param Scope     $scope Scope.
	 * @throws EvaluationException When an item fails.
	 */
	private function array( DataValue $items, Path $path, Scope $scope ): NodeResult {
		$built       = array();
		$sensitivity = Sensitivity::STANDARD;

		foreach ( self::items( $items, $path ) as $index => $item ) {
			$value       = $this->present( $item, $path->with( $index ), $scope, false );
			$built[]     = $value->value;
			$sensitivity = Sensitivity::highest( $sensitivity, $value->sensitivity );
		}

		return new NodeResult( self::list_value( $built, $path ), $sensitivity );
	}

	/**
	 * Evaluates a map node: the body once per source element, in order.
	 *
	 * @param DataValue $node  Node.
	 * @param Path      $path  Location.
	 * @param Scope     $scope Enclosing scope (the source is evaluated there).
	 * @throws EvaluationException When the source or a body fails.
	 */
	private function map( DataValue $node, Path $path, Scope $scope ): NodeResult {
		$source = $this->source( $node, $path, $scope );
		$body   = self::member( $node, 'body', $path );
		$built  = array();

		// A mapped value is derived from its source: it keeps the source's sensitivity even
		// when the body reads only `index` (ADR-0012 amendment D).
		$sensitivity = $source->sensitivity;

		foreach ( $source->value->list_items() as $index => $element ) {
			$value       = $this->present( $body, $path->with( 'body' ), self::element( $source, $element, $index ), false );
			$built[]     = $value->value;
			$sensitivity = Sensitivity::highest( $sensitivity, $value->sensitivity );
		}

		$this->trace_collection( $path, $scope, 'map', count( $built ), count( $built ) );

		return new NodeResult( self::list_value( $built, $path ), $sensitivity );
	}

	/**
	 * Evaluates a filter node: the source elements whose condition holds, in order.
	 *
	 * @param DataValue $node  Node.
	 * @param Path      $path  Location.
	 * @param Scope     $scope Enclosing scope (the source is evaluated there).
	 * @throws EvaluationException When the source or a condition fails.
	 */
	private function filter( DataValue $node, Path $path, Scope $scope ): NodeResult {
		$source    = $this->source( $node, $path, $scope );
		$condition = self::member( $node, 'condition', $path );
		$elements  = $source->value->list_items();
		$kept      = array();

		// Which elements are kept reveals the data the condition compared, so the result is as
		// sensitive as the source and every operand evaluated for this filter.
		$sensitivity = $source->sensitivity;

		foreach ( $elements as $index => $element ) {
			$operands = $this->operands( self::element( $source, $element, $index ), $sensitivity );
			if ( $this->conditions->evaluate( $condition, $path->with( 'condition' ), $operands, $this->context ) ) {
				$kept[] = $element;
			}
		}

		$this->trace_collection( $path, $scope, 'filter', count( $elements ), count( $kept ) );

		// A filter keeps the source's element declaration (ADR-0012).
		return new NodeResult( self::list_value( $kept, $path ), $sensitivity, $source->item_type, $source->item_schema );
	}

	/**
	 * Evaluates the source of a map or filter and checks that it is a list within the limit.
	 *
	 * @param DataValue $node  Map or filter node.
	 * @param Path      $path  Location.
	 * @param Scope     $scope Enclosing scope.
	 * @throws EvaluationException When the source fails, is not a list or is too large.
	 */
	private function source( DataValue $node, Path $path, Scope $scope ): NodeResult {
		$source_path = $path->with( 'source' );
		$source      = $this->present( self::member( $node, 'source', $path ), $source_path, $scope, false );

		if ( $source->value->is_missing() || ValueType::LIST !== $source->value->type() ) {
			EvaluationException::raise( 'webhook_craft_collection_source_not_list', $source_path );
		}

		$this->context->budget()->assert_collection_size( count( $source->value->list_items() ), $path );

		return $source;
	}

	/**
	 * The element scope for one source element. The element type is the declared one or,
	 * for lists without a declaration (literals), the element's own type, which the validator
	 * has already constrained.
	 *
	 * @param NodeResult $source  Source.
	 * @param DataValue  $element Element.
	 * @param int        $index   Index.
	 */
	private static function element( NodeResult $source, DataValue $element, int $index ): Scope {
		return Scope::element( $element, $index, $source->item_type ?? $element->type(), $source->item_schema, $source->sensitivity );
	}

	/**
	 * The operand evaluator handed to the condition evaluator for a scope. It raises
	 * `$sensitivity` to that of every operand it evaluates.
	 *
	 * @param Scope       $scope       Scope.
	 * @param Sensitivity $sensitivity Highest operand sensitivity, updated.
	 * @return \Closure(DataValue, Path): DataValue
	 */
	private function operands( Scope $scope, Sensitivity &$sensitivity ): \Closure {
		return function ( DataValue $node, Path $path ) use ( $scope, &$sensitivity ): DataValue {
			$operand     = $this->present( $node, $path, $scope, true );
			$sensitivity = Sensitivity::highest( $sensitivity, $operand->sensitivity );

			return $operand->value;
		};
	}

	/**
	 * Applies the node's missing-value policy to a missing value.
	 *
	 * @param DataValue  $node         Node.
	 * @param Path       $path         Location.
	 * @param NodeResult $result       Value after transforms.
	 * @param bool       $object_entry Whether the node is the value of an object entry.
	 * @param bool       $operand      Whether the node is a condition operand.
	 * @return NodeResult|null Null when the entry is omitted.
	 * @throws EvaluationException Under the `error` policy, or for an invalid policy.
	 */
	private function missing_policy( DataValue $node, Path $path, NodeResult $result, bool $object_entry, bool $operand ): ?NodeResult {
		if ( ! $result->value->is_missing() ) {
			return $result;
		}

		$explicit = $node->object_get( 'on_missing' );
		if ( $explicit->is_missing() ) {
			// Decision D7: the flow-wide policy covers payload nodes, not condition operands.
			if ( $operand ) {
				return $result;
			}

			$policy = $this->flow_policy;
		} else {
			$policy = self::text_member( $node, 'on_missing', $path );
		}

		$this->trace(
			$path,
			null,
			'missing.policy',
			null,
			array(
				'policy'      => $policy,
				'sensitivity' => $result->sensitivity->value,
			)
		);

		// A fallback is a literal: it carries no element declaration of the absent value
		// (ADR-0012 amendment G), but keeps the node's sensitivity.
		return match ( $policy ) {
			'error'   => EvaluationException::raise( 'webhook_craft_value_missing', $path ),
			'null'    => new NodeResult( DataValue::null(), $result->sensitivity ),
			'omit'    => $object_entry ? null : EvaluationException::raise( 'webhook_craft_omit_outside_object_entry', $path->with( 'on_missing' ) ),
			'default' => new NodeResult( self::member( $node, 'default_value', $path ), $result->sensitivity ),
			default   => EvaluationException::raise( 'webhook_craft_invalid_value', $path->with( 'on_missing' ) ),
		};
	}

	/**
	 * Records a trace entry, when tracing.
	 *
	 * @param Path                           $path       Location.
	 * @param Scope|null                     $scope      Scope, for the element index.
	 * @param string                         $step       Step name.
	 * @param NodeResult|null                $result     Final node value to describe, if any.
	 * @param array<string, string|int|bool> $attributes Further attributes.
	 */
	private function trace( Path $path, ?Scope $scope, string $step, ?NodeResult $result, array $attributes ): void {
		$trace = $this->context->trace();
		if ( null === $trace ) {
			return;
		}

		if ( null !== $scope && $scope->is_element() ) {
			$attributes['index'] = $scope->index();
		}

		if ( null !== $result ) {
			$attributes += TraceValue::describe( $result->value, $result->sensitivity, $trace->shows_values() );
		}

		$trace->record( $path, $step, $attributes );
	}

	/**
	 * Records an iteration summary.
	 *
	 * @param Path   $path   Location.
	 * @param Scope  $scope  Enclosing scope.
	 * @param string $kind   `map` or `filter`.
	 * @param int    $count  Source elements.
	 * @param int    $output Output elements.
	 */
	private function trace_collection( Path $path, Scope $scope, string $kind, int $count, int $output ): void {
		$this->trace(
			$path,
			$scope,
			'collection.iterated',
			null,
			array(
				'kind'   => $kind,
				'count'  => $count,
				'output' => $output,
			)
		);
	}

	/**
	 * Parses a reference that the validator has accepted.
	 *
	 * @param string $text Reference text.
	 * @param Path   $path Location.
	 * @throws EvaluationException When the reference is malformed.
	 */
	private static function reference( string $text, Path $path ): FieldReference {
		try {
			return FieldReference::parse( $text );
		} catch ( InvalidArgumentException $e ) {
			EvaluationException::raise_from( $e, 'webhook_craft_invalid_reference', $path );
		}
	}

	/**
	 * A required member.
	 *
	 * @param DataValue $node   Object.
	 * @param string    $member Member name.
	 * @param Path      $path   Location of the object.
	 * @throws EvaluationException When absent.
	 */
	private static function member( DataValue $node, string $member, Path $path ): DataValue {
		$value = $node->object_get( $member );
		if ( $value->is_missing() ) {
			EvaluationException::raise( 'webhook_craft_required_member', $path->with( $member ) );
		}

		return $value;
	}

	/**
	 * A required string member.
	 *
	 * @param DataValue $node   Object.
	 * @param string    $member Member name.
	 * @param Path      $path   Location of the object.
	 * @throws EvaluationException When absent or not a string.
	 */
	private static function text_member( DataValue $node, string $member, Path $path ): string {
		$raw = self::member( $node, $member, $path )->raw();
		if ( ! is_string( $raw ) ) {
			EvaluationException::raise( 'webhook_craft_invalid_type', $path->with( $member ) );
		}

		return $raw;
	}

	/**
	 * The elements of a list member.
	 *
	 * @param DataValue $value List.
	 * @param Path      $path  Location.
	 * @return list<DataValue>
	 * @throws EvaluationException When not a list.
	 */
	private static function items( DataValue $value, Path $path ): array {
		if ( ValueType::LIST !== $value->type() ) {
			EvaluationException::raise( 'webhook_craft_invalid_type', $path );
		}

		return $value->list_items();
	}

	/**
	 * Builds an object value, rejecting duplicate or reserved keys at runtime too.
	 *
	 * @param array $entries Entries.
	 * @param Path  $path    Location.
	 * @throws EvaluationException When the entries are invalid.
	 *
	 * @phpstan-param list<array{0: string, 1: DataValue}> $entries
	 */
	private static function object_value( array $entries, Path $path ): DataValue {
		try {
			return DataValue::object_from_entries( $entries );
		} catch ( InvalidArgumentException $e ) {
			EvaluationException::raise_from( $e, 'webhook_craft_invalid_key', $path );
		}
	}

	/**
	 * Builds a list value.
	 *
	 * @param array $items Items.
	 * @param Path  $path  Location.
	 * @throws EvaluationException When an item is invalid.
	 *
	 * @phpstan-param list<DataValue> $items
	 */
	private static function list_value( array $items, Path $path ): DataValue {
		try {
			return DataValue::list_of( $items );
		} catch ( InvalidArgumentException $e ) {
			EvaluationException::raise_from( $e, 'webhook_craft_invalid_value', $path );
		}
	}
}
