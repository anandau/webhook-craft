/**
 * What the visual builders offer at each place in the tree: the fields in scope, and the
 * type a node produces, so pickers can list only the transformers and operators that fit.
 *
 * Types here are hints for the pickers. The server stays authoritative: it validates the
 * definition on save and publish, and evaluates it in previews.
 */

/**
 * Internal dependencies
 */
import type {
	Catalog,
	FieldInfo,
	OperatorInfo,
	TransformerInfo,
} from '../api/flows';
import { JsonObject } from '../json/strict';
import type { JsonValue } from '../json/strict';

export interface ScopeField extends FieldInfo {
	/** The reference a node uses, such as `order.total`, `item.sku` or `index`. */
	ref: string;
	/** The group a picker shows the field under. */
	group: string;
}

/** The element of the innermost map or filter, when there is one. */
export interface ItemScope {
	/** The item's type, when the source list declares it. */
	type: string | null;
	/** The item's fields, when the source list declares them. */
	fields: FieldInfo[] | null;
}

export interface Scope {
	fields: ScopeField[];
	item: ItemScope | null;
}

/** What a node is known to produce; null members are unknown. */
export interface NodeType {
	type: string | null;
	nullable: boolean;
	itemType: string | null;
	itemSchema: FieldInfo[] | null;
}

const UNKNOWN: NodeType = {
	type: null,
	nullable: false,
	itemType: null,
	itemSchema: null,
};

/**
 * The fields a trigger offers, grouped by provider, in catalog order.
 *
 * @param catalog Catalog.
 * @param trigger Trigger ID.
 */
export function rootScope( catalog: Catalog, trigger: string ): Scope {
	const info = catalog.triggers.find( ( entry ) => entry.id === trigger );
	const fields: ScopeField[] = [];
	for ( const provider of catalog.providers ) {
		if ( info === undefined || ! info.providers.includes( provider.id ) ) {
			continue;
		}
		for ( const field of provider.fields ) {
			fields.push( { ...field, ref: field.id, group: provider.label } );
		}
	}
	return { fields, item: null };
}

/**
 * The scope inside a map body or filter condition over a source of the given type: the
 * root fields stay available, and `item`, `item.<field>` and `index` refer to the element.
 *
 * @param scope  Enclosing scope.
 * @param source What the source list produces.
 */
export function itemScope( scope: Scope, source: NodeType ): Scope {
	return {
		fields: scope.fields,
		item: { type: source.itemType, fields: source.itemSchema },
	};
}

/**
 * Every field a picker offers in a scope: the root fields, then the element's.
 *
 * @param scope Scope.
 * @param group Group label for the element's fields.
 */
export function scopeFields( scope: Scope, group: string ): ScopeField[] {
	if ( scope.item === null ) {
		return scope.fields;
	}
	const element: ScopeField[] = [
		{
			id: 'item',
			ref: 'item',
			label: 'item',
			type: scope.item.type ?? '',
			nullable: false,
			sensitivity: 'standard',
			description: '',
			itemType: null,
			itemSchema: scope.item.fields,
			group,
		},
		{
			id: 'index',
			ref: 'index',
			label: 'index',
			type: 'integer',
			nullable: false,
			sensitivity: 'standard',
			description: '',
			itemType: null,
			itemSchema: null,
			group,
		},
	];
	for ( const field of scope.item.fields ?? [] ) {
		element.push( { ...field, ref: 'item.' + field.id, group } );
	}
	return [ ...element, ...scope.fields ];
}

/**
 * The field a reference names in a scope, or null when it names none.
 *
 * @param scope Scope.
 * @param ref   Field reference.
 */
export function findField( scope: Scope, ref: string ): ScopeField | null {
	return (
		scopeFields( scope, '' ).find( ( field ) => field.ref === ref ) ?? null
	);
}

function literalType( value: JsonValue ): string | null {
	if ( value === null ) {
		return 'null';
	}
	if ( typeof value === 'string' ) {
		return 'string';
	}
	if ( typeof value === 'boolean' ) {
		return 'boolean';
	}
	if ( typeof value === 'number' ) {
		return Number.isInteger( value ) ? 'integer' : null;
	}
	return Array.isArray( value ) ? 'array' : 'object';
}

/**
 * What a node produces before its transformers.
 *
 * @param node    Node.
 * @param scope   Scope the node is in.
 * @param catalog Catalog.
 */
function baseType(
	node: JsonObject,
	scope: Scope,
	catalog: Catalog
): NodeType {
	switch ( node.get( 'kind' ) ) {
		case 'literal': {
			const value = node.get( 'value' );
			return value === undefined
				? UNKNOWN
				: { ...UNKNOWN, type: literalType( value ) };
		}
		case 'field': {
			const ref = node.get( 'ref' );
			const field =
				typeof ref === 'string' ? findField( scope, ref ) : null;
			if ( field === null || field.type === '' ) {
				return UNKNOWN;
			}
			return {
				type: field.type,
				nullable: field.nullable,
				itemType: field.itemType,
				itemSchema: field.itemSchema,
			};
		}
		case 'template':
			return { ...UNKNOWN, type: 'string' };
		case 'object':
			return { ...UNKNOWN, type: 'object' };
		case 'array':
		case 'map':
			return { ...UNKNOWN, type: 'array' };
		case 'filter': {
			const source = node.get( 'source' );
			const of =
				source instanceof JsonObject
					? nodeType( source, scope, catalog )
					: UNKNOWN;
			return { ...of, type: 'array', nullable: false };
		}
		default:
			return UNKNOWN;
	}
}

/**
 * The transformer a step names, or null.
 *
 * @param catalog Catalog.
 * @param id      Transformer ID.
 */
export function transformer(
	catalog: Catalog,
	id: string
): TransformerInfo | null {
	return catalog.transformers.find( ( entry ) => entry.id === id ) ?? null;
}

/**
 * What a node produces after the first `steps` of its transformers (all of them when
 * omitted). After a transformer with more than one output type, the type is unknown.
 *
 * @param node    Node.
 * @param scope   Scope the node is in.
 * @param catalog Catalog.
 * @param steps   How many transformers to apply.
 */
export function nodeType(
	node: JsonObject,
	scope: Scope,
	catalog: Catalog,
	steps?: number
): NodeType {
	let current = baseType( node, scope, catalog );
	const transforms = node.get( 'transforms' );
	if ( ! Array.isArray( transforms ) ) {
		return current;
	}
	for ( const step of transforms.slice( 0, steps ?? transforms.length ) ) {
		const id = step instanceof JsonObject ? step.get( 'id' ) : undefined;
		const info = typeof id === 'string' ? transformer( catalog, id ) : null;
		const outputs = info?.outputTypes ?? [];
		const single = outputs.length === 1 ? ( outputs[ 0 ] ?? null ) : null;
		current = {
			type: single,
			nullable: outputs.includes( 'null' ),
			itemType: single === current.type ? current.itemType : null,
			itemSchema: single === current.type ? current.itemSchema : null,
		};
	}
	return current;
}

function fits( types: readonly string[], node: NodeType ): boolean {
	if ( node.type === null ) {
		return true;
	}
	return (
		types.includes( node.type ) ||
		( node.nullable && types.includes( 'null' ) )
	);
}

/**
 * The transformers that accept what a node produces, all of them when that is unknown.
 *
 * @param catalog Catalog.
 * @param input   What the node produces so far.
 */
export function transformersFor(
	catalog: Catalog,
	input: NodeType
): TransformerInfo[] {
	return catalog.transformers.filter( ( entry ) =>
		fits( entry.acceptedTypes, input )
	);
}

/**
 * The operators whose left side accepts what a node produces, all of them when that is
 * unknown.
 *
 * @param catalog Catalog.
 * @param left    What the left side produces.
 */
export function operatorsFor(
	catalog: Catalog,
	left: NodeType
): OperatorInfo[] {
	return catalog.operators.filter( ( entry ) =>
		fits( entry.leftTypes, left )
	);
}

/**
 * A short description of a type for labels, such as `string`, `string or null` or `any`.
 *
 * @param node What a node produces.
 */
export function typeLabel( node: NodeType ): string {
	if ( node.type === null ) {
		return 'any';
	}
	const name =
		node.type === 'array' && node.itemType !== null
			? `array of ${ node.itemType }`
			: node.type;
	return node.nullable && node.type !== 'null' ? `${ name } or null` : name;
}
