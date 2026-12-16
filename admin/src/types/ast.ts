/**
 * Flow definition AST, schema version 1.
 *
 * Mirrors schema/flow-definition.v1.schema.json, which is the shared structural contract.
 * The PHP validator is authoritative; these types only help the admin UI stay in sync.
 * Optional members use `?:` so "absent" stays distinct from an explicit `null` value.
 */

export type JsonValue =
	| null
	| boolean
	| number
	| string
	| JsonValue[]
	| { [ key: string ]: JsonValue };

export interface TransformStep {
	id: string;
	options: Record< string, JsonValue >;
}

export type MissingPolicy = 'error' | 'null' | 'omit' | 'default';

interface NodeCommon {
	transforms?: TransformStep[];
	on_missing?: MissingPolicy;
	default_value?: JsonValue;
}

export interface LiteralNode extends NodeCommon {
	kind: 'literal';
	value: JsonValue;
}

export interface FieldNode extends NodeCommon {
	kind: 'field';
	ref: string;
}

export interface TemplateNode extends NodeCommon {
	kind: 'template';
	template: string;
}

export interface ObjectEntry {
	key: string;
	value: PayloadNode;
}

export interface ObjectNode extends NodeCommon {
	kind: 'object';
	entries: ObjectEntry[];
}

export interface ArrayNode extends NodeCommon {
	kind: 'array';
	items: PayloadNode[];
}

export interface MapNode extends NodeCommon {
	kind: 'map';
	source: PayloadNode;
	body: PayloadNode;
}

export interface FilterNode extends NodeCommon {
	kind: 'filter';
	source: PayloadNode;
	condition: ConditionGroup;
}

export type PayloadNode =
	| LiteralNode
	| FieldNode
	| TemplateNode
	| ObjectNode
	| ArrayNode
	| MapNode
	| FilterNode;

export type PayloadNodeKind = PayloadNode[ 'kind' ];

export interface ConditionRule {
	kind: 'rule';
	left: PayloadNode;
	operator: string;
	right?: PayloadNode;
}

export interface ConditionGroup {
	kind: 'group';
	mode: 'all' | 'any';
	children: Array< ConditionGroup | ConditionRule >;
}

export type HttpMethod = 'POST' | 'PUT' | 'PATCH' | 'DELETE' | 'GET';

export type BodyFormat = 'json' | 'form' | 'text' | 'none';

export type Authentication =
	| { type: 'none' }
	| { type: 'bearer' | 'basic' | 'api_key_header'; credential: string };

export interface Destination {
	url: string;
	method: HttpMethod;
	body_format: BodyFormat;
	headers: Array< { name: string; value: string } >;
	query: Array< { key: string; value: PayloadNode } >;
	authentication: Authentication;
	timeout_seconds: number;
}

export interface DeliveryPolicy {
	max_attempts: number;
	retry_mode: 'safe_only' | 'at_least_once';
	missing_value_policy: 'error' | 'null';
	receiver_idempotency?: { header: string };
}

export interface FlowDefinitionV1 {
	schema_version: 1;
	trigger: { id: string; options: Record< string, JsonValue > };
	conditions: ConditionGroup | null;
	payload: PayloadNode;
	destination: Destination;
	delivery: DeliveryPolicy;
}

export const PAYLOAD_NODE_KINDS: readonly PayloadNodeKind[] = [
	'literal',
	'field',
	'template',
	'object',
	'array',
	'map',
	'filter',
] as const;
