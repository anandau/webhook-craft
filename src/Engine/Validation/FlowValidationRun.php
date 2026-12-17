<?php
/**
 * One flow validation pass.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

use Exception;
use InvalidArgumentException;
use Throwable;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\OptionSchema;
use WPVibes\WebhookCraft\Domain\Registry\StableId;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Domain\Validation\ValidationError;
use WPVibes\WebhookCraft\Domain\Validation\ValidationResult;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Data\FieldReference;
use WPVibes\WebhookCraft\Engine\Json\JsonEncodeException;
use WPVibes\WebhookCraft\Engine\Json\JsonLimits;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Payload\TemplateParser;

/**
 * Stateful traversal behind FlowValidator. One instance validates one definition.
 *
 * @internal
 */
final class FlowValidationRun {

	private const NODE_MEMBERS = array(
		'literal'  => array( 'value' ),
		'field'    => array( 'ref' ),
		'template' => array( 'template' ),
		'object'   => array( 'entries' ),
		'array'    => array( 'items' ),
		'map'      => array( 'source', 'body' ),
		'filter'   => array( 'source', 'condition' ),
	);

	private const NODE_COMMON = array( 'transforms', 'on_missing', 'default_value' );

	private const MISSING_POLICIES      = array( 'error', 'null', 'omit', 'default' );
	private const FLOW_MISSING_POLICIES = array( 'error', 'null' );
	private const METHODS               = array( 'POST', 'PUT', 'PATCH', 'DELETE', 'GET' );
	private const BODY_FORMATS          = array( 'json', 'form', 'text', 'none' );
	private const AUTHENTICATION_TYPES  = array( 'none', 'bearer', 'basic', 'api_key_header' );
	private const RETRY_MODES           = array( 'safe_only', 'at_least_once' );
	private const CONDITION_MODES       = array( 'all', 'any' );

	/**
	 * `^https://[^\s#]+$` of the v1 schema, with `\s` spelled out as the ECMAScript set that
	 * JSON Schema validators use: Unicode space separators, U+FEFF and line terminators.
	 */
	private const URL_PATTERN = '/^https:\/\/[^\t\n\x{0B}\f\r\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}#]+\z/u';

	private const HEADER_NAME_PATTERN = "/^[!#$%&'*+.^_`|~0-9A-Za-z-]+\\z/";
	private const ERROR_CODE_PATTERN  = '/^webhook_craft_[a-z0-9_]+\z/';

	/**
	 * Collected errors.
	 *
	 * @var list<ValidationError>
	 */
	private array $errors = array();

	/**
	 * Whether the error limit was reached.
	 *
	 * @var bool
	 */
	private bool $overflow = false;

	/**
	 * Every error reported, including those beyond MAX_VALIDATION_ERRORS that are not stored.
	 * Validity decisions use this count, never the number of stored errors.
	 *
	 * @var int
	 */
	private int $error_count = 0;

	/**
	 * Flow-wide default for nodes without `on_missing` (ADR-0007): `error` or `null`.
	 * Read before the conditions and payload are validated; invalid values are reported
	 * by delivery() and treated as `error` here.
	 *
	 * @var string
	 */
	private string $flow_missing_policy = 'error';

	/**
	 * Whether a query parameter value is being validated. Output-only `json_number` values
	 * (ADR-0010) belong in the payload only.
	 *
	 * @var bool
	 */
	private bool $in_query = false;

	/**
	 * Nodes seen.
	 *
	 * @var int
	 */
	private int $nodes = 0;

	/**
	 * Condition rules seen.
	 *
	 * @var int
	 */
	private int $rules = 0;

	/**
	 * The flow's trigger, when registered.
	 *
	 * @var TriggerDefinition|null
	 */
	private ?TriggerDefinition $trigger = null;

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
	}

	/**
	 * Validates a definition.
	 *
	 * @param DataValue $definition Definition.
	 */
	public function run( DataValue $definition ): ValidationResult {
		// Same value rules and limits as the strict decoder, for every entry point.
		$violation = JsonLimits::for_configuration()->first_violation( $definition );
		if ( null !== $violation ) {
			$this->errors[] = new ValidationError( $violation['code'], $violation['pointer'] );

			return new ValidationResult( $this->errors );
		}

		// The 256 KiB configuration limit applies to the canonical compact serialization.
		try {
			JsonSerializer::for_configuration()->serialize( $definition );
		} catch ( JsonEncodeException $e ) {
			$code           = 'webhook_craft_json_too_large' === $e->getMessage() ? 'webhook_craft_config_too_large' : $e->getMessage();
			$this->errors[] = new ValidationError( $code, $e->pointer );

			return new ValidationResult( $this->errors );
		}

		$root = Path::root();

		$members = $this->members(
			$definition,
			$root,
			array( 'schema_version', 'trigger', 'conditions', 'payload', 'destination', 'delivery' ),
			array()
		);

		if ( null === $members ) {
			return new ValidationResult( $this->errors );
		}

		$this->flow_missing_policy = self::declared_flow_missing_policy( $members['delivery'] ?? null );

		if ( isset( $members['schema_version'] ) ) {
			$version = $members['schema_version'];
			if ( ValueType::INTEGER !== $version->type() || FlowSchema::CURRENT_VERSION !== $version->raw() ) {
				$this->error( 'webhook_craft_unsupported_schema_version', $root->with( 'schema_version' ) );
			}
		}

		if ( isset( $members['trigger'] ) ) {
			$this->trigger_member( $members['trigger'], $root->with( 'trigger' ) );
		}

		if ( isset( $members['conditions'] ) && ValueType::NULL !== $members['conditions']->type() ) {
			$this->group( $members['conditions'], $root->with( 'conditions' ), 1, 0, null );
		}

		if ( isset( $members['payload'] ) ) {
			$this->node( $members['payload'], $root->with( 'payload' ), 1, null, false, false );
		}

		if ( isset( $members['destination'] ) ) {
			$this->destination( $members['destination'], $root->with( 'destination' ) );
		}

		if ( isset( $members['delivery'] ) ) {
			$this->delivery( $members['delivery'], $root->with( 'delivery' ) );
		}

		if ( $this->nodes > FlowSchema::MAX_NODES ) {
			$this->error( 'webhook_craft_too_many_nodes', $root );
		}

		if ( $this->rules > FlowSchema::MAX_CONDITION_RULES ) {
			$this->error( 'webhook_craft_too_many_condition_rules', $root );
		}

		return new ValidationResult( $this->errors );
	}

	/**
	 * Validates the trigger member and remembers the trigger definition.
	 *
	 * @param DataValue $value Trigger member.
	 * @param Path      $path  Location.
	 */
	private function trigger_member( DataValue $value, Path $path ): void {
		$members = $this->members( $value, $path, array( 'id', 'options' ), array() );
		if ( null === $members ) {
			return;
		}

		$id = isset( $members['id'] ) ? $this->string_value( $members['id'], $path->with( 'id' ) ) : null;
		if ( null !== $id ) {
			if ( ! StableId::is_namespaced( $id ) ) {
				$this->error( 'webhook_craft_invalid_identifier', $path->with( 'id' ) );
			} else {
				$this->trigger = $this->catalog->trigger( $id );
				if ( null === $this->trigger ) {
					$this->error( 'webhook_craft_unknown_trigger', $path->with( 'id' ) );
				}
			}
		}

		if ( isset( $members['options'] ) ) {
			$this->options( $members['options'], $path->with( 'options' ), $this->trigger?->options_schema() );
		}
	}

	/**
	 * Validates one payload or operand node and infers its static type.
	 *
	 * @param DataValue         $node         Node.
	 * @param Path              $path         Location.
	 * @param int               $depth        Node depth (1 for a top-level node).
	 * @param ElementScope|null $element      Enclosing map/filter element, or null at root.
	 * @param bool              $object_entry Whether the node is the value of an object entry.
	 * @param bool              $in_condition Whether the node is inside a condition operand.
	 * @param bool              $operand      Whether the node is itself a rule operand.
	 */
	private function node( DataValue $node, Path $path, int $depth, ?ElementScope $element, bool $object_entry, bool $in_condition, bool $operand = false ): ?StaticType {
		++$this->nodes;

		if ( $depth > FlowSchema::MAX_DEPTH ) {
			$this->error( 'webhook_craft_node_too_deep', $path );

			return null;
		}

		if ( ValueType::OBJECT !== $node->type() ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return null;
		}

		$kind_value = $node->object_get( 'kind' );
		if ( $kind_value->is_missing() ) {
			$this->error( 'webhook_craft_required_member', $path->with( 'kind' ) );

			return null;
		}

		$kind = $this->string_value( $kind_value, $path->with( 'kind' ) );
		if ( null === $kind ) {
			return null;
		}

		if ( ! isset( self::NODE_MEMBERS[ $kind ] ) ) {
			$this->error( 'webhook_craft_unknown_node_kind', $path->with( 'kind' ) );

			return null;
		}

		$members = $this->members( $node, $path, array_merge( array( 'kind' ), self::NODE_MEMBERS[ $kind ] ), self::NODE_COMMON );
		if ( null === $members ) {
			return null;
		}

		if ( $in_condition && ( 'map' === $kind || 'filter' === $kind ) ) {
			$this->error( 'webhook_craft_collection_node_in_condition', $path );
		}

		$type = null;

		// Whether the node can produce a missing value before its missing-value policy applies.
		// Literals, object and array constructors, and map and filter (whose source applies
		// its own policy) are always present. Field and template nodes are refined below; when
		// their member is invalid they stay possibly missing, and the error is reported there.
		$may_miss = 'field' === $kind || 'template' === $kind;

		if ( 'literal' === $kind && isset( $members['value'] ) ) {
			$type = $this->json_value( $members['value'], $path->with( 'value' ) );
		} elseif ( 'field' === $kind && isset( $members['ref'] ) ) {
			$reference = $this->string_value( $members['ref'], $path->with( 'ref' ) );
			$type      = null === $reference ? null : $this->reference( $reference, $path->with( 'ref' ), $element, $may_miss );
		} elseif ( 'template' === $kind && isset( $members['template'] ) ) {
			$type = $this->template( $members['template'], $path->with( 'template' ), $element, $may_miss );
		} elseif ( 'object' === $kind && isset( $members['entries'] ) ) {
			$type = $this->object_node( $members['entries'], $path->with( 'entries' ), $depth, $element, $in_condition );
		} elseif ( 'array' === $kind && isset( $members['items'] ) ) {
			$type = $this->array_node( $members['items'], $path->with( 'items' ), $depth, $element, $in_condition );
		} elseif ( 'map' === $kind || 'filter' === $kind ) {
			$type = $this->collection_node( $kind, $members, $path, $depth, $element, $in_condition );
		}

		if ( isset( $members['transforms'] ) ) {
			$type = $this->transforms( $members['transforms'], $path->with( 'transforms' ), $type, $may_miss );
		}

		// `json_number` is written only into the payload body (ADR-0010): never in a condition
		// operand or a query parameter, including inside a list or object. Templates and
		// transform steps reject it where they read it.
		if ( null !== $type && $type->holds_json_number() && ( $in_condition || $this->in_query ) ) {
			$this->error( 'webhook_craft_json_number_not_allowed', $path );
		}

		return $this->missing_policy( $members, $path, $object_entry, $type, $may_miss, $operand );
	}

	/**
	 * Validates a field reference in its scope and returns the field's static type.
	 *
	 * Sets `$may_miss` when the reference can resolve to missing: root fields and
	 * `item.<field>` can be absent; the bare `item` and `index` are always present. An
	 * invalid reference counts as possibly missing; it is reported here.
	 *
	 * @param string            $text     Reference text.
	 * @param Path              $path     Location.
	 * @param ElementScope|null $element  Enclosing element scope.
	 * @param bool              $may_miss Set to whether the reference can be missing.
	 */
	private function reference( string $text, Path $path, ?ElementScope $element, bool &$may_miss ): ?StaticType {
		try {
			$reference = FieldReference::parse( $text );
		} catch ( InvalidArgumentException $e ) {
			$may_miss = true;
			$this->error( 'webhook_craft_invalid_reference', $path );

			return null;
		}

		$may_miss = FieldReference::ROOT === $reference->kind || FieldReference::ITEM === $reference->kind;

		if ( FieldReference::ROOT === $reference->kind ) {
			$field = $this->catalog->fields()->field( $reference->field_id );
			if ( null === $field ) {
				$this->error( 'webhook_craft_unknown_field', $path );

				return null;
			}

			$provider = $this->catalog->fields()->provider( $reference->field_id );
			if ( null !== $this->trigger && null !== $provider
				&& ! in_array( $provider->definition()->id(), $this->trigger->provider_ids(), true ) ) {
				$this->error( 'webhook_craft_field_not_available_for_trigger', $path );
			}

			return StaticType::of_field( $field );
		}

		if ( null === $element ) {
			$this->error( 'webhook_craft_reference_out_of_scope', $path );

			return null;
		}

		if ( FieldReference::INDEX === $reference->kind ) {
			return StaticType::of( ValueType::INTEGER );
		}

		if ( FieldReference::ELEMENT === $reference->kind ) {
			if ( null === $element->element_types || array() === $element->element_types ) {
				$this->error( 'webhook_craft_item_type_unknown', $path );

				return null;
			}

			return new StaticType( $element->element_types, $element->item_schema, null, $element->json_number );
		}

		if ( null !== $element->element_types && ! in_array( ValueType::OBJECT, $element->element_types, true ) ) {
			$this->error( 'webhook_craft_item_not_object', $path );

			return null;
		}

		if ( null === $element->item_schema ) {
			$this->error( 'webhook_craft_item_schema_unknown', $path );

			return null;
		}

		$field = $element->field( $reference->field_id );
		if ( null === $field ) {
			$this->error( 'webhook_craft_unknown_item_field', $path );

			return null;
		}

		return StaticType::of_field( $field );
	}

	/**
	 * Validates a template's grammar and references.
	 *
	 * Sets `$may_miss` when any referenced value can be missing, computed in this single,
	 * length-checked parse. A template that is too long or does not parse is reported and
	 * counts as possibly missing.
	 *
	 * @param DataValue         $value    Template member.
	 * @param Path              $path     Location.
	 * @param ElementScope|null $element  Enclosing element scope.
	 * @param bool              $may_miss Set to whether the template can be missing.
	 */
	private function template( DataValue $value, Path $path, ?ElementScope $element, bool &$may_miss ): ?StaticType {
		$may_miss = true;

		$template = $this->string_value( $value, $path );
		if ( null === $template ) {
			return null;
		}

		if ( self::characters( $template ) > FlowSchema::MAX_TEMPLATE_CHARACTERS ) {
			$this->error( 'webhook_craft_template_too_long', $path );

			return StaticType::of( ValueType::STRING );
		}

		try {
			$segments = TemplateParser::parse( $template );
		} catch ( InvalidArgumentException $e ) {
			$this->error( $e->getMessage(), $path );

			return StaticType::of( ValueType::STRING );
		}

		$may_miss = false;
		foreach ( $segments as $segment ) {
			if ( TemplateParser::REFERENCE !== $segment['type'] ) {
				continue;
			}

			$reference_may_miss = false;
			$type               = $this->reference( $segment['value'], $path, $element, $reference_may_miss );
			$may_miss           = $may_miss || $reference_may_miss;
			// A token must be able to render: a type that can only be null, an object or a
			// list fails for every value (ADR-0012 §6, ADR-0013 §2). Nullable scalars pass.
			if ( null !== $type && $type->only( array( ValueType::OBJECT, ValueType::LIST, ValueType::NULL ) ) ) {
				$this->error( 'webhook_craft_template_reference_not_scalar', $path );
			} elseif ( null !== $type && $type->holds_json_number() ) {
				$this->error( 'webhook_craft_json_number_not_allowed', $path );
			}
		}

		return StaticType::of( ValueType::STRING );
	}

	/**
	 * Validates object node entries: keys, duplicates and values.
	 *
	 * @param DataValue         $value        Entries member.
	 * @param Path              $path         Location.
	 * @param int               $depth        Depth of the object node.
	 * @param ElementScope|null $element      Enclosing element scope.
	 * @param bool              $in_condition Whether inside a condition operand.
	 */
	private function object_node( DataValue $value, Path $path, int $depth, ?ElementScope $element, bool $in_condition ): StaticType {
		$entries = $this->list_value( $value, $path );
		if ( null !== $entries && count( $entries ) > FlowSchema::MAX_OBJECT_ENTRIES ) {
			$this->error( 'webhook_craft_too_many_entries', $path );
		}

		$seen        = array();
		$json_number = false;
		foreach ( $entries ?? array() as $index => $entry ) {
			$entry_path = $path->with( $index );
			$members    = $this->members( $entry, $entry_path, array( 'key', 'value' ), array() );
			if ( null === $members ) {
				continue;
			}

			$key = isset( $members['key'] ) ? $this->string_value( $members['key'], $entry_path->with( 'key' ) ) : null;
			if ( null !== $key ) {
				if ( in_array( $key, FlowSchema::RESERVED_KEYS, true ) ) {
					$this->error( 'webhook_craft_reserved_key', $entry_path->with( 'key' ) );
				} elseif ( '' === $key || self::characters( $key ) > FlowSchema::MAX_KEY_CHARACTERS ) {
					$this->error( 'webhook_craft_invalid_key', $entry_path->with( 'key' ) );
				} elseif ( isset( $seen[ $key ] ) ) {
					$this->error( 'webhook_craft_duplicate_key', $entry_path->with( 'key' ) );
				}
				$seen[ $key ] = true;
			}

			if ( isset( $members['value'] ) ) {
				$type        = $this->node( $members['value'], $entry_path->with( 'value' ), $depth + 1, $element, true, $in_condition );
				$json_number = $json_number || ( null !== $type && $type->holds_json_number() );
			}
		}

		return new StaticType( array( ValueType::OBJECT ), null, null, $json_number );
	}

	/**
	 * Validates array node items.
	 *
	 * @param DataValue         $value        Items member.
	 * @param Path              $path         Location.
	 * @param int               $depth        Depth of the array node.
	 * @param ElementScope|null $element      Enclosing element scope.
	 * @param bool              $in_condition Whether inside a condition operand.
	 */
	private function array_node( DataValue $value, Path $path, int $depth, ?ElementScope $element, bool $in_condition ): StaticType {
		$items = $this->list_value( $value, $path );
		if ( null !== $items && count( $items ) > FlowSchema::MAX_ARRAY_ITEMS ) {
			$this->error( 'webhook_craft_too_many_items', $path );
		}

		$json_number = false;
		foreach ( $items ?? array() as $index => $item ) {
			$type        = $this->node( $item, $path->with( $index ), $depth + 1, $element, false, $in_condition );
			$json_number = $json_number || ( null !== $type && $type->holds_json_number() );
		}

		return new StaticType( array( ValueType::LIST ), null, null, $json_number );
	}

	/**
	 * Validates a map or filter node.
	 *
	 * @param string                   $kind         `map` or `filter`.
	 * @param array<string, DataValue> $members      Node members.
	 * @param Path                     $path         Node location.
	 * @param int                      $depth        Node depth.
	 * @param ElementScope|null        $element      Enclosing element scope (the source is evaluated there).
	 * @param bool                     $in_condition Whether inside a condition operand.
	 */
	private function collection_node( string $kind, array $members, Path $path, int $depth, ?ElementScope $element, bool $in_condition ): StaticType {
		$source = null;
		if ( isset( $members['source'] ) ) {
			$source = $this->node( $members['source'], $path->with( 'source' ), $depth + 1, $element, false, $in_condition );
			if ( null !== $source && ! $source->may_be( ValueType::LIST ) ) {
				$this->error( 'webhook_craft_collection_source_not_list', $path->with( 'source' ) );
			}
		}

		$item_schema = $source?->item_schema();
		$json_number = null !== $source && $source->holds_json_number();
		$inner       = new ElementScope( $source?->element_types(), $item_schema, $json_number );

		if ( 'map' === $kind ) {
			$body = null;
			if ( isset( $members['body'] ) ) {
				$body = $this->node( $members['body'], $path->with( 'body' ), $depth + 1, $inner, false, $in_condition );
			}

			return new StaticType( array( ValueType::LIST ), null, $body?->types(), null !== $body && $body->holds_json_number() );
		}

		if ( isset( $members['condition'] ) ) {
			$this->group( $members['condition'], $path->with( 'condition' ), 1, $depth, $inner );
		}

		return new StaticType( array( ValueType::LIST ), $item_schema, $source?->element_types(), $json_number );
	}

	/**
	 * Validates a transform chain and returns the resulting static type.
	 *
	 * Tracks in `$may_miss` whether the chain's output can be missing. A missing input skips
	 * a step that does not accept missing, so the possibility passes through it; a step that
	 * accepts missing replaces it with its own; any step that can return missing adds it.
	 * An unknown or invalid step counts as possibly missing; it is reported here.
	 *
	 * @param DataValue       $value    Transforms member.
	 * @param Path            $path     Location.
	 * @param StaticType|null $type     Input type, when known.
	 * @param bool            $may_miss Whether the input can be missing; updated for the output.
	 */
	private function transforms( DataValue $value, Path $path, ?StaticType $type, bool &$may_miss ): ?StaticType {
		$steps = $this->list_value( $value, $path );
		if ( null === $steps ) {
			$may_miss = true;

			return null;
		}

		if ( count( $steps ) > FlowSchema::MAX_TRANSFORMS_PER_NODE ) {
			$this->error( 'webhook_craft_too_many_transforms', $path );
		}

		foreach ( $steps as $index => $step ) {
			$step_path = $path->with( $index );
			$members   = $this->members( $step, $step_path, array( 'id', 'options' ), array() );
			if ( null === $members ) {
				$type     = null;
				$may_miss = true;
				continue;
			}

			$transformer = null;
			$id          = isset( $members['id'] ) ? $this->string_value( $members['id'], $step_path->with( 'id' ) ) : null;
			if ( null !== $id ) {
				if ( ! StableId::is_namespaced( $id ) ) {
					$this->error( 'webhook_craft_invalid_identifier', $step_path->with( 'id' ) );
				} else {
					$transformer = $this->catalog->transformer( $id );
					if ( null === $transformer ) {
						$this->error( 'webhook_craft_unknown_transformer', $step_path->with( 'id' ) );
					}
				}
			}

			if ( null === $transformer ) {
				if ( isset( $members['options'] ) ) {
					$this->options( $members['options'], $step_path->with( 'options' ), null );
				}
				$type     = null;
				$may_miss = true;
				continue;
			}

			$definition = $transformer->definition();

			if ( isset( $members['options'] ) ) {
				$options = $this->options( $members['options'], $step_path->with( 'options' ), $definition->options_schema() );
				if ( null !== $options ) {
					try {
						$transformer->validate_options( $options );
					} catch ( Exception $e ) {
						$code = 1 === preg_match( self::ERROR_CODE_PATTERN, $e->getMessage() ) ? $e->getMessage() : 'webhook_craft_invalid_transform_options';
						$this->error( $code, $step_path->with( 'options' ) );
					} catch ( Throwable ) {
						// Errors (TypeError and the like) are a broken callback, not a reported
						// rejection: map them to a safe code and discard the message.
						$this->error( 'webhook_craft_invalid_transform_options', $step_path->with( 'options' ) );
					}
				}
			}

			// A `json_number` is final (ADR-0013 §5): no step may read it, not even inside a list.
			if ( null !== $type && $type->holds_json_number() ) {
				$this->error( 'webhook_craft_json_number_not_allowed', $step_path );
			} elseif ( null !== $type && ! $type->accepted_as_transform_input( $definition->accepted_types() ) ) {
				$this->error( 'webhook_craft_transform_type_mismatch', $step_path );
			}

			$type     = new StaticType( $definition->output_types() );
			$may_miss = ( $may_miss && ! $definition->accepts_missing() ) || $definition->returns_missing();
		}

		return $type;
	}

	/**
	 * Validates `on_missing` and `default_value`, and widens the static type accordingly.
	 *
	 * @param array<string, DataValue> $members      Node members.
	 * @param Path                     $path         Node location.
	 * @param bool                     $object_entry Whether the node is an object entry value.
	 * @param StaticType|null          $type         Type so far.
	 * @param bool                     $may_miss     Whether the node can produce a missing value.
	 * @param bool                     $operand      Whether the node is a rule operand.
	 */
	private function missing_policy( array $members, Path $path, bool $object_entry, ?StaticType $type, bool $may_miss, bool $operand ): ?StaticType {
		$policy = null;
		if ( isset( $members['on_missing'] ) ) {
			$policy = $this->enum_value( $members['on_missing'], $path->with( 'on_missing' ), self::MISSING_POLICIES );
		}

		if ( 'omit' === $policy && ! $object_entry ) {
			$this->error( 'webhook_craft_omit_outside_object_entry', $path->with( 'on_missing' ) );
		}

		$has_default = isset( $members['default_value'] );

		if ( 'default' === $policy && ! $has_default ) {
			$this->error( 'webhook_craft_required_member', $path->with( 'default_value' ) );
		}

		if ( $has_default && 'default' !== $policy ) {
			$this->error( 'webhook_craft_default_value_without_default_policy', $path->with( 'default_value' ) );
		}

		// A fallback can only replace a missing value, so it widens the type only of nodes that
		// can be missing; guaranteed-present nodes keep their exact types.
		if ( $has_default ) {
			$default = $this->json_value( $members['default_value'], $path->with( 'default_value' ) );
			if ( null !== $type && $may_miss ) {
				$type = $type->union( $default );
			}
		}

		// A node without `on_missing` inherits the flow-wide policy, so the inherited and the
		// explicit form of the same policy infer the same type. Explicit policies win. A rule
		// operand inherits nothing (decision D7): a missing operand makes the rule false.
		$inherited = $operand ? null : $this->flow_missing_policy;
		$effective = $policy ?? ( isset( $members['on_missing'] ) ? null : $inherited );

		if ( 'null' === $effective && null !== $type && $may_miss ) {
			$type = $type->with( ValueType::NULL );
		}

		return $type;
	}

	/**
	 * The flow-wide missing-value policy as declared, or `error` when absent or invalid.
	 * Reports nothing: delivery() validates the member.
	 *
	 * @param DataValue|null $delivery Delivery member, if present.
	 */
	private static function declared_flow_missing_policy( ?DataValue $delivery ): string {
		if ( null === $delivery || ValueType::OBJECT !== $delivery->type() ) {
			return 'error';
		}

		$policy = $delivery->object_get( 'missing_value_policy' );
		$raw    = $policy->is_missing() ? null : $policy->raw();

		return is_string( $raw ) && in_array( $raw, self::FLOW_MISSING_POLICIES, true ) ? $raw : 'error';
	}

	/**
	 * Validates a condition group.
	 *
	 * @param DataValue         $value       Group.
	 * @param Path              $path        Location.
	 * @param int               $group_depth Group nesting level (1 for the outermost group).
	 * @param int               $node_depth  Node depth of the owner (0 for flow conditions).
	 * @param ElementScope|null $element     Enclosing element scope.
	 */
	private function group( DataValue $value, Path $path, int $group_depth, int $node_depth, ?ElementScope $element ): void {
		if ( $group_depth > FlowSchema::MAX_CONDITION_DEPTH ) {
			$this->error( 'webhook_craft_condition_too_deep', $path );

			return;
		}

		$members = $this->members( $value, $path, array( 'kind', 'mode', 'children' ), array() );
		if ( null === $members ) {
			return;
		}

		if ( isset( $members['kind'] ) ) {
			$kind = $this->string_value( $members['kind'], $path->with( 'kind' ) );
			if ( null !== $kind && 'group' !== $kind ) {
				$this->error( 'webhook_craft_invalid_condition_kind', $path->with( 'kind' ) );
			}
		}

		if ( isset( $members['mode'] ) ) {
			$this->enum_value( $members['mode'], $path->with( 'mode' ), self::CONDITION_MODES );
		}

		if ( ! isset( $members['children'] ) ) {
			return;
		}

		$children = $this->list_value( $members['children'], $path->with( 'children' ) );
		if ( null === $children ) {
			return;
		}

		if ( array() === $children ) {
			$this->error( 'webhook_craft_empty_condition_group', $path->with( 'children' ) );
		}

		if ( count( $children ) > FlowSchema::MAX_CONDITION_RULES ) {
			$this->error( 'webhook_craft_too_many_condition_children', $path->with( 'children' ) );
		}

		foreach ( $children as $index => $child ) {
			$child_path = $path->with( 'children' )->with( $index );

			if ( ValueType::OBJECT !== $child->type() ) {
				$this->error( 'webhook_craft_invalid_type', $child_path );
				continue;
			}

			$kind_value = $child->object_get( 'kind' );
			if ( $kind_value->is_missing() ) {
				$this->error( 'webhook_craft_required_member', $child_path->with( 'kind' ) );
				continue;
			}

			$kind = $this->string_value( $kind_value, $child_path->with( 'kind' ) );
			if ( 'group' === $kind ) {
				$this->group( $child, $child_path, $group_depth + 1, $node_depth, $element );
			} elseif ( 'rule' === $kind ) {
				$this->rule( $child, $child_path, $node_depth, $element );
			} elseif ( null !== $kind ) {
				$this->error( 'webhook_craft_invalid_condition_kind', $child_path->with( 'kind' ) );
			}
		}
	}

	/**
	 * Validates a condition rule: operator, arity and operands.
	 *
	 * @param DataValue         $value      Rule.
	 * @param Path              $path       Location.
	 * @param int               $node_depth Node depth of the owner.
	 * @param ElementScope|null $element    Enclosing element scope.
	 */
	private function rule( DataValue $value, Path $path, int $node_depth, ?ElementScope $element ): void {
		++$this->rules;

		$members = $this->members( $value, $path, array( 'kind', 'left', 'operator' ), array( 'right' ) );
		if ( null === $members ) {
			return;
		}

		$operator = null;
		$id       = isset( $members['operator'] ) ? $this->string_value( $members['operator'], $path->with( 'operator' ) ) : null;
		if ( null !== $id ) {
			if ( ! StableId::is_simple( $id ) ) {
				$this->error( 'webhook_craft_invalid_identifier', $path->with( 'operator' ) );
			} else {
				$operator = $this->catalog->operator( $id );
				if ( null === $operator ) {
					$this->error( 'webhook_craft_unknown_operator', $path->with( 'operator' ) );
				}
			}
		}

		$left = null;
		if ( isset( $members['left'] ) ) {
			$left = $this->node( $members['left'], $path->with( 'left' ), $node_depth + 1, $element, false, true, true );
		}

		$right     = null;
		$has_right = isset( $members['right'] );
		if ( $has_right ) {
			$right = $this->node( $members['right'], $path->with( 'right' ), $node_depth + 1, $element, false, true, true );
		}

		if ( null === $operator ) {
			return;
		}

		$definition = $operator->definition();

		if ( $definition->requires_right() && ! $has_right ) {
			$this->error( 'webhook_craft_operator_requires_right', $path );
		}

		if ( ! $definition->requires_right() && $has_right ) {
			$this->error( 'webhook_craft_operator_takes_no_right', $path->with( 'right' ) );
		}

		// Only statically impossible combinations are errors; RUNTIME cases are checked by
		// the evaluator (1B) against the actual values.
		$compatibility = OperandCompatibility::check( $definition, $left, $has_right ? $right : null );

		if ( TypeCompatibility::NEVER === $compatibility['left'] ) {
			$this->error( 'webhook_craft_operand_type_mismatch', $path->with( 'left' ) );
		}

		if ( $has_right && TypeCompatibility::NEVER === $compatibility['right'] ) {
			$this->error( 'webhook_craft_operand_type_mismatch', $path->with( 'right' ) );
		}

		if ( $has_right && TypeCompatibility::NEVER === $compatibility['relation'] ) {
			$this->error( 'webhook_craft_operands_incompatible', $path );
		}
	}

	/**
	 * Validates the destination.
	 *
	 * @param DataValue $value Destination.
	 * @param Path      $path  Location.
	 */
	private function destination( DataValue $value, Path $path ): void {
		$members = $this->members(
			$value,
			$path,
			array( 'url', 'method', 'body_format', 'headers', 'query', 'authentication', 'timeout_seconds' ),
			array()
		);

		if ( null === $members ) {
			return;
		}

		if ( isset( $members['url'] ) ) {
			$url = $this->string_value( $members['url'], $path->with( 'url' ) );
			if ( null !== $url && ( strlen( $url ) > FlowSchema::MAX_URL_BYTES || 1 !== preg_match( self::URL_PATTERN, $url ) ) ) {
				$this->error( 'webhook_craft_invalid_url', $path->with( 'url' ) );
			}
		}

		$method = isset( $members['method'] ) ? $this->enum_value( $members['method'], $path->with( 'method' ), self::METHODS ) : null;
		$body   = isset( $members['body_format'] ) ? $this->enum_value( $members['body_format'], $path->with( 'body_format' ), self::BODY_FORMATS ) : null;

		if ( 'GET' === $method && null !== $body && 'none' !== $body ) {
			$this->error( 'webhook_craft_get_with_body', $path->with( 'body_format' ) );
		}

		if ( isset( $members['headers'] ) ) {
			$this->headers( $members['headers'], $path->with( 'headers' ) );
		}

		if ( isset( $members['query'] ) ) {
			$this->query( $members['query'], $path->with( 'query' ) );
		}

		if ( isset( $members['authentication'] ) ) {
			$this->authentication( $members['authentication'], $path->with( 'authentication' ) );
		}

		if ( isset( $members['timeout_seconds'] ) ) {
			$this->integer_in_range( $members['timeout_seconds'], $path->with( 'timeout_seconds' ), FlowSchema::MIN_TIMEOUT_SECONDS, FlowSchema::MAX_TIMEOUT_SECONDS );
		}
	}

	/**
	 * Validates static headers.
	 *
	 * @param DataValue $value Headers member.
	 * @param Path      $path  Location.
	 */
	private function headers( DataValue $value, Path $path ): void {
		$headers = $this->list_value( $value, $path );
		if ( null === $headers ) {
			return;
		}

		if ( count( $headers ) > FlowSchema::MAX_HEADERS ) {
			$this->error( 'webhook_craft_too_many_headers', $path );
		}

		foreach ( $headers as $index => $header ) {
			$header_path = $path->with( $index );
			$members     = $this->members( $header, $header_path, array( 'name', 'value' ), array() );
			if ( null === $members ) {
				continue;
			}

			if ( isset( $members['name'] ) ) {
				$this->header_name( $members['name'], $header_path->with( 'name' ) );
			}

			if ( isset( $members['value'] ) ) {
				$text = $this->string_value( $members['value'], $header_path->with( 'value' ) );
				if ( null !== $text && ( strlen( $text ) > FlowSchema::MAX_HEADER_BYTES || 1 === preg_match( '/[\r\n]/', $text ) ) ) {
					$this->error( 'webhook_craft_invalid_header_value', $header_path->with( 'value' ) );
				}
			}
		}
	}

	/**
	 * Validates query parameters; values are nodes in the root scope.
	 *
	 * @param DataValue $value Query member.
	 * @param Path      $path  Location.
	 */
	private function query( DataValue $value, Path $path ): void {
		$parameters = $this->list_value( $value, $path );
		if ( null === $parameters ) {
			return;
		}

		if ( count( $parameters ) > FlowSchema::MAX_QUERY_PARAMETERS ) {
			$this->error( 'webhook_craft_too_many_query_parameters', $path );
		}

		foreach ( $parameters as $index => $parameter ) {
			$parameter_path = $path->with( $index );
			$members        = $this->members( $parameter, $parameter_path, array( 'key', 'value' ), array() );
			if ( null === $members ) {
				continue;
			}

			if ( isset( $members['key'] ) ) {
				$key = $this->string_value( $members['key'], $parameter_path->with( 'key' ) );
				if ( null !== $key && ( '' === $key || self::characters( $key ) > FlowSchema::MAX_KEY_CHARACTERS ) ) {
					$this->error( 'webhook_craft_invalid_query_key', $parameter_path->with( 'key' ) );
				}
			}

			if ( isset( $members['value'] ) ) {
				$this->in_query = true;
				$this->node( $members['value'], $parameter_path->with( 'value' ), 1, null, false, false );
				$this->in_query = false;
			}
		}
	}

	/**
	 * Validates authentication: a type and, except for `none`, a credential alias.
	 *
	 * @param DataValue $value Authentication member.
	 * @param Path      $path  Location.
	 */
	private function authentication( DataValue $value, Path $path ): void {
		if ( ValueType::OBJECT !== $value->type() ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return;
		}

		$type_value = $value->object_get( 'type' );
		if ( $type_value->is_missing() ) {
			$this->error( 'webhook_craft_required_member', $path->with( 'type' ) );

			return;
		}

		$type = $this->enum_value( $type_value, $path->with( 'type' ), self::AUTHENTICATION_TYPES );
		if ( null === $type ) {
			return;
		}

		$required = 'none' === $type ? array( 'type' ) : array( 'type', 'credential' );
		$members  = $this->members( $value, $path, $required, array() );

		if ( null !== $members && isset( $members['credential'] ) ) {
			$alias = $this->string_value( $members['credential'], $path->with( 'credential' ) );
			if ( null !== $alias && ( '' === $alias || self::characters( $alias ) > FlowSchema::MAX_CREDENTIAL_ALIAS_LENGTH ) ) {
				$this->error( 'webhook_craft_invalid_credential_reference', $path->with( 'credential' ) );
			}
		}
	}

	/**
	 * Validates the delivery policy.
	 *
	 * @param DataValue $value Delivery member.
	 * @param Path      $path  Location.
	 */
	private function delivery( DataValue $value, Path $path ): void {
		$members = $this->members(
			$value,
			$path,
			array( 'max_attempts', 'retry_mode', 'missing_value_policy' ),
			array( 'receiver_idempotency' )
		);

		if ( null === $members ) {
			return;
		}

		if ( isset( $members['max_attempts'] ) ) {
			$this->integer_in_range( $members['max_attempts'], $path->with( 'max_attempts' ), FlowSchema::MIN_ATTEMPTS, FlowSchema::MAX_ATTEMPTS );
		}

		if ( isset( $members['retry_mode'] ) ) {
			$this->enum_value( $members['retry_mode'], $path->with( 'retry_mode' ), self::RETRY_MODES );
		}

		if ( isset( $members['missing_value_policy'] ) ) {
			$this->enum_value( $members['missing_value_policy'], $path->with( 'missing_value_policy' ), self::FLOW_MISSING_POLICIES );
		}

		if ( isset( $members['receiver_idempotency'] ) ) {
			$idempotency_path = $path->with( 'receiver_idempotency' );
			$idempotency      = $this->members( $members['receiver_idempotency'], $idempotency_path, array( 'header' ), array() );
			if ( null !== $idempotency && isset( $idempotency['header'] ) ) {
				$this->header_name( $idempotency['header'], $idempotency_path->with( 'header' ) );
			}
		}
	}

	/**
	 * Validates an options object: size, keys, configuration JSON values and, when given,
	 * the definition's option schema. Returns the options when they are valid.
	 *
	 * @param DataValue                 $value  Options member.
	 * @param Path                      $path   Location.
	 * @param array<string, mixed>|null $schema Option schema, or null for structural checks only.
	 * @return array<string, DataValue>|null
	 */
	private function options( DataValue $value, Path $path, ?array $schema ): ?array {
		if ( ValueType::OBJECT !== $value->type() ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return null;
		}

		$before  = $this->error_count;
		$entries = $value->object_entries();

		if ( count( $entries ) > FlowSchema::MAX_OPTION_PROPERTIES ) {
			$this->error( 'webhook_craft_too_many_options', $path );
		}

		$options = array();
		foreach ( $entries as $entry ) {
			$key_path = $path->with( $entry[0] );

			if ( in_array( $entry[0], FlowSchema::RESERVED_KEYS, true ) ) {
				$this->error( 'webhook_craft_reserved_key', $key_path );
				continue;
			}

			if ( ! StableId::is_simple( $entry[0] ) ) {
				$this->error( 'webhook_craft_invalid_option_key', $key_path );
				continue;
			}

			$this->json_value( $entry[1], $key_path );
			$options[ $entry[0] ] = $entry[1];
		}

		if ( null !== $schema ) {
			// Collect only what can still be stored plus one, so the overflow marker is set
			// and the work stays bounded. At least one is always collected, so validity is
			// known even after overflow.
			$remaining = max( 1, FlowSchema::MAX_VALIDATION_ERRORS - count( $this->errors ) + 1 );
			foreach ( OptionSchema::validate( $schema, $value, $path, $remaining ) as $error ) {
				$this->error_at( $error->code, $error->pointer );
			}
		}

		return $this->error_count === $before ? $options : null;
	}

	/**
	 * Checks configuration JSON keys recursively (ADR-0007) and returns its static type.
	 *
	 * Value types, numbers and depth are already enforced for the whole definition by
	 * JsonLimits; this adds the reserved-key and key-length rules and infers the element
	 * types of literal lists.
	 *
	 * @param DataValue $value Value.
	 * @param Path      $path  Location.
	 */
	private function json_value( DataValue $value, Path $path ): StaticType {
		$type = $value->type();

		if ( ValueType::LIST === $type ) {
			$element_types = array();
			foreach ( $value->list_items() as $index => $item ) {
				$this->json_value( $item, $path->with( $index ) );
				$element_types[] = $item->type();
			}

			return new StaticType( array( ValueType::LIST ), null, $element_types );
		}

		if ( ValueType::OBJECT === $type ) {
			foreach ( $value->object_entries() as $entry ) {
				$member_path = $path->with( $entry[0] );
				if ( in_array( $entry[0], FlowSchema::RESERVED_KEYS, true ) ) {
					$this->error( 'webhook_craft_reserved_key', $member_path );
				} elseif ( self::characters( $entry[0] ) > FlowSchema::MAX_KEY_CHARACTERS ) {
					$this->error( 'webhook_craft_invalid_key', $member_path );
				}
				$this->json_value( $entry[1], $member_path );
			}
		}

		return StaticType::of( $type );
	}

	/**
	 * Validates a header name token.
	 *
	 * @param DataValue $value Value.
	 * @param Path      $path  Location.
	 */
	private function header_name( DataValue $value, Path $path ): void {
		$name = $this->string_value( $value, $path );
		if ( null !== $name && ( strlen( $name ) > FlowSchema::MAX_KEY_CHARACTERS || 1 !== preg_match( self::HEADER_NAME_PATTERN, $name ) ) ) {
			$this->error( 'webhook_craft_invalid_header_name', $path );
		}
	}

	/**
	 * Checks that an object has exactly the allowed members and all required ones.
	 *
	 * @param DataValue $value    Value.
	 * @param Path      $path     Location.
	 * @param array     $required Required members.
	 * @param array     $optional Optional members.
	 * @return array<string, DataValue>|null Present allowed members, or null when not an object.
	 *
	 * @phpstan-param list<string> $required
	 * @phpstan-param list<string> $optional
	 */
	private function members( DataValue $value, Path $path, array $required, array $optional ): ?array {
		if ( ValueType::OBJECT !== $value->type() ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return null;
		}

		$allowed = array_merge( $required, $optional );
		$members = array();

		foreach ( $value->object_entries() as $entry ) {
			if ( ! in_array( $entry[0], $allowed, true ) ) {
				$this->error( 'webhook_craft_unknown_member', $path->with( $entry[0] ) );
				continue;
			}

			$members[ $entry[0] ] = $entry[1];
		}

		foreach ( $required as $name ) {
			if ( ! isset( $members[ $name ] ) ) {
				$this->error( 'webhook_craft_required_member', $path->with( $name ) );
			}
		}

		return $members;
	}

	/**
	 * String value, or null after reporting a type error.
	 *
	 * @param DataValue $value Value.
	 * @param Path      $path  Location.
	 */
	private function string_value( DataValue $value, Path $path ): ?string {
		$raw = $value->raw();
		if ( ValueType::STRING !== $value->type() || ! is_string( $raw ) ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return null;
		}

		return $raw;
	}

	/**
	 * List items, or null after reporting a type error.
	 *
	 * @param DataValue $value Value.
	 * @param Path      $path  Location.
	 * @return list<DataValue>|null
	 */
	private function list_value( DataValue $value, Path $path ): ?array {
		if ( ValueType::LIST !== $value->type() ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return null;
		}

		return $value->list_items();
	}

	/**
	 * Enumerated string value, or null after reporting an error.
	 *
	 * @param DataValue $value   Value.
	 * @param Path      $path    Location.
	 * @param array     $allowed Allowed values.
	 *
	 * @phpstan-param list<string> $allowed
	 */
	private function enum_value( DataValue $value, Path $path, array $allowed ): ?string {
		$text = $this->string_value( $value, $path );
		if ( null === $text ) {
			return null;
		}

		if ( ! in_array( $text, $allowed, true ) ) {
			$this->error( 'webhook_craft_invalid_value', $path );

			return null;
		}

		return $text;
	}

	/**
	 * Checks an integer member against a range.
	 *
	 * @param DataValue $value   Value.
	 * @param Path      $path    Location.
	 * @param int       $minimum Minimum.
	 * @param int       $maximum Maximum.
	 */
	private function integer_in_range( DataValue $value, Path $path, int $minimum, int $maximum ): void {
		$raw = $value->raw();
		if ( ValueType::INTEGER !== $value->type() || ! is_int( $raw ) ) {
			$this->error( 'webhook_craft_invalid_type', $path );

			return;
		}

		if ( $raw < $minimum || $raw > $maximum ) {
			$this->error( 'webhook_craft_out_of_range', $path );
		}
	}

	/**
	 * Records an error.
	 *
	 * @param string $code Code.
	 * @param Path   $path Location.
	 */
	private function error( string $code, Path $path ): void {
		$this->error_at( $code, $path->to_pointer() );
	}

	/**
	 * Records an error at a pointer, up to MAX_VALIDATION_ERRORS.
	 *
	 * @param string $code    Code.
	 * @param string $pointer Pointer.
	 */
	private function error_at( string $code, string $pointer ): void {
		++$this->error_count;

		if ( count( $this->errors ) >= FlowSchema::MAX_VALIDATION_ERRORS ) {
			if ( ! $this->overflow ) {
				$this->overflow = true;
				$this->errors[] = new ValidationError( 'webhook_craft_too_many_errors', '' );
			}

			return;
		}

		$this->errors[] = new ValidationError( $code, $pointer );
	}

	/**
	 * Unicode code points in a string, matching JSON Schema length semantics.
	 *
	 * @param string $text Text.
	 */
	private static function characters( string $text ): int {
		$count = preg_match_all( '/./su', $text );

		return false === $count ? PHP_INT_MAX : $count;
	}
}
