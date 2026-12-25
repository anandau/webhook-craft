/**
 * The formatting steps of a value: which ones the picker offers and under which heading, the
 * first step that cannot take what the step before gives it, and the conversion that fixes it.
 *
 * Types here are hints for the builder. The server stays authoritative: it validates the
 * definition on save and publish, and evaluates it in previews.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Catalog, TransformerInfo } from '../api/flows';
import { JsonObject } from '../json/strict';
import { nodeType, transformer } from './scope';
import type { NodeType, Scope } from './scope';

/** The picker's headings, in the order shown. */
export const STEP_GROUPS = [
	'text',
	'number',
	'date',
	'list',
	'convert',
	'other',
] as const;

export type StepGroup = ( typeof STEP_GROUPS )[ number ];

/**
 * The picker heading a transformer is listed under, from its catalog category.
 *
 * @param info Transformer.
 */
export function stepGroup( info: TransformerInfo ): StepGroup {
	switch ( info.category ) {
		case 'text':
			return 'text';
		case 'number':
			return 'number';
		case 'date':
			return 'date';
		case 'collection':
			return 'list';
		case 'type':
			return 'convert';
		default:
			return 'other';
	}
}

/**
 * A picker heading in words.
 *
 * @param group Heading.
 */
export function stepGroupLabel( group: StepGroup ): string {
	switch ( group ) {
		case 'text':
			return __( 'Text', 'webhook-craft' );
		case 'number':
			return __( 'Number', 'webhook-craft' );
		case 'date':
			return __( 'Date', 'webhook-craft' );
		case 'list':
			return __( 'List', 'webhook-craft' );
		case 'convert':
			return __( 'Convert', 'webhook-craft' );
		default:
			return __( 'Other', 'webhook-craft' );
	}
}

/**
 * Whether a transformer takes a value of this type; any when the type is unknown. As in the
 * add-step list, a value that may be null fits a step that takes either.
 *
 * @param info  Transformer.
 * @param input What the value is so far.
 */
export function accepts( info: TransformerInfo, input: NodeType ): boolean {
	if ( input.type === null ) {
		return true;
	}

	return (
		info.acceptedTypes.includes( input.type ) ||
		( input.nullable && info.acceptedTypes.includes( 'null' ) )
	);
}

export interface PickerGroups {
	/** The offered transformers under each heading, in catalog order; empty headings left out. */
	groups: Array< { group: StepGroup; entries: TransformerInfo[] } >;
	/** How many transformers matching the search were left out because they take another type. */
	hidden: number;
}

/**
 * What the step picker offers for a value: the transformers that take it and match the search
 * (by name, ID or description), grouped by heading.
 *
 * @param catalog Catalog.
 * @param input   What the value is so far.
 * @param search  Search text; empty for all.
 */
export function pickerGroups(
	catalog: Catalog,
	input: NodeType,
	search: string
): PickerGroups {
	const needle = search.trim().toLowerCase();
	const matching = catalog.transformers.filter(
		( info ) =>
			needle === '' ||
			[ info.label, info.id, info.description ].some( ( text ) =>
				text.toLowerCase().includes( needle )
			)
	);
	const offered = matching.filter( ( info ) => accepts( info, input ) );

	return {
		groups: STEP_GROUPS.map( ( group ) => ( {
			group,
			entries: offered.filter( ( info ) => stepGroup( info ) === group ),
		} ) ).filter( ( entry ) => entry.entries.length > 0 ),
		hidden: matching.length - offered.length,
	};
}

/**
 * A conversion that turns a value of this type into one the step takes, such as "Convert to
 * text" before "Uppercase"; null when there is none.
 *
 * @param catalog Catalog.
 * @param input   What the value is before the step.
 * @param step    The step that cannot take it.
 */
export function converterFor(
	catalog: Catalog,
	input: NodeType,
	step: TransformerInfo
): TransformerInfo | null {
	return (
		catalog.transformers.find(
			( info ) =>
				stepGroup( info ) === 'convert' &&
				info.id !== step.id &&
				accepts( info, input ) &&
				info.outputTypes.length > 0 &&
				info.outputTypes.every( ( type ) =>
					step.acceptedTypes.includes( type )
				)
		) ?? null
	);
}

export interface StepMismatch {
	/** The step's position in the chain. */
	index: number;
	step: TransformerInfo;
	/** What the value is before the step. */
	input: NodeType;
}

/**
 * The first of a node's own steps that cannot take what the step before gives it; null when
 * every known step fits. A step whose input type is unknown fits.
 *
 * @param node    Node.
 * @param scope   Fields in scope.
 * @param catalog Catalog.
 */
export function firstMismatch(
	node: JsonObject,
	scope: Scope,
	catalog: Catalog
): StepMismatch | null {
	const steps = node.get( 'transforms' );
	if ( ! Array.isArray( steps ) ) {
		return null;
	}
	for ( const [ index, raw ] of steps.entries() ) {
		const id = raw instanceof JsonObject ? raw.get( 'id' ) : undefined;
		const step = typeof id === 'string' ? transformer( catalog, id ) : null;
		if ( step === null ) {
			continue;
		}
		const input = nodeType( node, scope, catalog, index );
		if ( ! accepts( step, input ) ) {
			return { index, step, input };
		}
	}

	return null;
}
