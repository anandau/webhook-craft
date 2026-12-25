/**
 * Plain-words summaries of a definition's sections, for the editor's section list, and
 * the list of what a draft changes from the published revision, for "Review edits".
 * Both read only the definition the editor already holds; nothing is sent or stored.
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Catalog } from '../api/flows';
import { JsonObject, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { TABS } from './model';
import type { TabName } from './model';

export function sectionTitle( section: TabName ): string {
	switch ( section ) {
		case 'trigger':
			return __( 'Trigger', 'webhook-craft' );
		case 'conditions':
			return __( 'Conditions', 'webhook-craft' );
		case 'payload':
			return __( 'Payload', 'webhook-craft' );
		case 'destination':
			return __( 'Destination', 'webhook-craft' );
		default:
			return __( 'Delivery', 'webhook-craft' );
	}
}

/**
 * One line per section, such as "Order paid", "Every event" or "Up to 5 attempts".
 *
 * @param root    Definition.
 * @param catalog Catalog, for trigger names.
 */
export function sectionSummaries(
	root: JsonObject,
	catalog: Catalog
): Record< TabName, string > {
	return {
		trigger: triggerSummary( root, catalog ),
		conditions: conditionsSummary( root.get( 'conditions' ) ),
		payload: payloadSummary( root.get( 'payload' ) ),
		destination: destinationSummary( root ),
		delivery: deliverySummary( root ),
	};
}

function member( value: JsonValue | undefined, key: string ): JsonValue {
	return value instanceof JsonObject ? ( value.get( key ) ?? null ) : null;
}

function triggerId( root: JsonObject ): string {
	const id = member( root.get( 'trigger' ), 'id' );
	return typeof id === 'string' ? id : '';
}

function triggerName( id: string, catalog: Catalog ): string {
	return catalog.triggers.find( ( each ) => each.id === id )?.label ?? id;
}

function triggerSummary( root: JsonObject, catalog: Catalog ): string {
	const id = triggerId( root );
	return id === ''
		? __( 'Not chosen', 'webhook-craft' )
		: triggerName( id, catalog );
}

function conditionsSummary( value: JsonValue | undefined ): string {
	if ( ! ( value instanceof JsonObject ) ) {
		return __( 'Every event', 'webhook-craft' );
	}

	const children = value.get( 'children' );
	const count = Array.isArray( children ) ? children.length : 1;
	return value.get( 'mode' ) === 'any'
		? sprintf(
				/* translators: %d: number of conditions. */
				_n(
					'%d condition, any can match',
					'%d conditions, any can match',
					count,
					'webhook-craft'
				),
				count
			)
		: sprintf(
				/* translators: %d: number of conditions. */
				_n(
					'%d condition',
					'%d conditions, all must match',
					count,
					'webhook-craft'
				),
				count
			);
}

function payloadKeys( value: JsonValue | undefined ): string[] | null {
	if (
		! ( value instanceof JsonObject ) ||
		value.get( 'kind' ) !== 'object'
	) {
		return null;
	}

	const entries = value.get( 'entries' );
	return ( Array.isArray( entries ) ? entries : [] ).map( ( entry ) => {
		const key = member( entry, 'key' );
		return typeof key === 'string' ? key : '';
	} );
}

function payloadSummary( value: JsonValue | undefined ): string {
	const keys = payloadKeys( value );
	if ( keys === null ) {
		return value instanceof JsonObject
			? __( 'Custom payload', 'webhook-craft' )
			: __( 'Not set', 'webhook-craft' );
	}

	return keys.length === 0
		? __( 'No fields yet', 'webhook-craft' )
		: sprintf(
				/* translators: %d: number of payload fields. */
				_n( '%d field', '%d fields', keys.length, 'webhook-craft' ),
				keys.length
			);
}

/**
 * The host of an address, without its path, query or credentials; null when there is none.
 *
 * @param url Address as typed.
 */
export function hostOf( url: string ): string | null {
	if ( url === '' ) {
		return null;
	}

	try {
		return new URL( url ).host || null;
	} catch {
		return null;
	}
}

function destinationSummary( root: JsonObject ): string {
	const url = member( root.get( 'destination' ), 'url' );
	const host = typeof url === 'string' ? hostOf( url ) : null;
	if ( host !== null ) {
		return host;
	}

	return typeof url === 'string' && url !== ''
		? __( 'Address not valid', 'webhook-craft' )
		: __( 'Not set', 'webhook-craft' );
}

function deliverySummary( root: JsonObject ): string {
	const attempts = member( root.get( 'delivery' ), 'max_attempts' );
	return typeof attempts === 'number'
		? sprintf(
				/* translators: %d: most delivery attempts. */
				_n(
					'%d attempt',
					'Up to %d attempts',
					attempts,
					'webhook-craft'
				),
				attempts
			)
		: __( 'Not set', 'webhook-craft' );
}

export interface Change {
	section: TabName | 'other';
	text: string;
}

function same( a: JsonValue | undefined, b: JsonValue | undefined ): boolean {
	return stringifyJson( a ?? null ) === stringifyJson( b ?? null );
}

function scalar( value: JsonValue ): string | null {
	if ( value === null ) {
		return __( 'none', 'webhook-craft' );
	}
	if ( typeof value === 'string' ) {
		return value === '' ? __( 'empty', 'webhook-craft' ) : value;
	}
	if ( typeof value === 'number' || typeof value === 'boolean' ) {
		return String( value );
	}

	return null;
}

const MEMBER_LABELS: Record< string, () => string > = {
	method: () => __( 'Method', 'webhook-craft' ),
	body_format: () => __( 'Body format', 'webhook-craft' ),
	headers: () => __( 'Headers', 'webhook-craft' ),
	query: () => __( 'Query parameters', 'webhook-craft' ),
	authentication: () => __( 'Authentication', 'webhook-craft' ),
	timeout_seconds: () => __( 'Timeout (seconds)', 'webhook-craft' ),
	max_attempts: () => __( 'Attempts', 'webhook-craft' ),
	retry_mode: () => __( 'Retry', 'webhook-craft' ),
	missing_value_policy: () =>
		__( 'When a value is missing', 'webhook-craft' ),
};

/**
 * Member-by-member changes of an object section, such as "Attempts: 3 → 5". The address is
 * named by its host only.
 *
 * @param section Section.
 * @param before  Published value.
 * @param after   Draft value.
 */
function memberChanges(
	section: TabName,
	before: JsonValue | undefined,
	after: JsonValue | undefined
): Change[] {
	if (
		! ( before instanceof JsonObject ) ||
		! ( after instanceof JsonObject )
	) {
		return [ { section, text: __( 'Changed', 'webhook-craft' ) } ];
	}

	const keys = [
		...before.entries.map( ( [ key ] ) => key ),
		...after.entries
			.map( ( [ key ] ) => key )
			.filter( ( key ) => ! before.has( key ) ),
	];
	const changes: Change[] = [];
	for ( const key of keys ) {
		const was = before.get( key );
		const now = after.get( key );
		if ( same( was, now ) ) {
			continue;
		}

		if ( key === 'url' ) {
			const from = typeof was === 'string' ? hostOf( was ) : null;
			const to = typeof now === 'string' ? hostOf( now ) : null;
			changes.push( {
				section,
				text:
					from !== to && from !== null && to !== null
						? sprintf(
								/* translators: 1: old host, 2: new host. */
								__( 'Address: %1$s → %2$s', 'webhook-craft' ),
								from,
								to
							)
						: __( 'Address changed', 'webhook-craft' ),
			} );
			continue;
		}

		const label = MEMBER_LABELS[ key ]?.() ?? key;
		const from = was === undefined ? null : scalar( was );
		const to = now === undefined ? null : scalar( now );
		changes.push( {
			section,
			text:
				from !== null && to !== null
					? sprintf(
							/* translators: 1: setting, 2: old value, 3: new value. */
							__( '%1$s: %2$s → %3$s', 'webhook-craft' ),
							label,
							from,
							to
						)
					: sprintf(
							/* translators: %s: setting. */
							__( '%s changed', 'webhook-craft' ),
							label
						),
		} );
	}

	return changes;
}

function payloadChanges(
	before: JsonValue | undefined,
	after: JsonValue | undefined
): Change[] {
	const was = payloadKeys( before );
	const now = payloadKeys( after );
	if (
		was === null ||
		now === null ||
		! ( before instanceof JsonObject ) ||
		! ( after instanceof JsonObject )
	) {
		return [
			{ section: 'payload', text: __( 'Changed', 'webhook-craft' ) },
		];
	}

	const entry = ( root: JsonObject, key: string ) => {
		const entries = root.get( 'entries' );
		return ( Array.isArray( entries ) ? entries : [] ).find(
			( each ) => member( each, 'key' ) === key
		);
	};
	const changes: Change[] = [];
	for ( const key of now.filter( ( each ) => ! was.includes( each ) ) ) {
		changes.push( {
			section: 'payload',
			/* translators: %s: payload field name. */
			text: sprintf( __( 'Added “%s”', 'webhook-craft' ), key ),
		} );
	}
	for ( const key of was.filter( ( each ) => ! now.includes( each ) ) ) {
		changes.push( {
			section: 'payload',
			/* translators: %s: payload field name. */
			text: sprintf( __( 'Removed “%s”', 'webhook-craft' ), key ),
		} );
	}
	for ( const key of now.filter( ( each ) => was.includes( each ) ) ) {
		if ( ! same( entry( before, key ), entry( after, key ) ) ) {
			changes.push( {
				section: 'payload',
				/* translators: %s: payload field name. */
				text: sprintf( __( 'Changed “%s”', 'webhook-craft' ), key ),
			} );
		}
	}

	const common = now.filter( ( each ) => was.includes( each ) );
	const order = was.filter( ( each ) => now.includes( each ) );
	if ( changes.length === 0 && common.join( '\n' ) !== order.join( '\n' ) ) {
		changes.push( {
			section: 'payload',
			text: __( 'Fields reordered', 'webhook-craft' ),
		} );
	}

	return changes.length === 0
		? [ { section: 'payload', text: __( 'Changed', 'webhook-craft' ) } ]
		: changes;
}

/**
 * What the draft changes from the published revision, section by section; empty when they
 * are the same.
 *
 * @param live    Published definition.
 * @param draft   Draft definition.
 * @param catalog Catalog, for trigger names.
 */
export function definitionChanges(
	live: JsonObject,
	draft: JsonObject,
	catalog: Catalog
): Change[] {
	const changes: Change[] = [];
	for ( const section of TABS ) {
		const before = live.get( section );
		const after = draft.get( section );
		if ( same( before, after ) ) {
			continue;
		}

		switch ( section ) {
			case 'trigger': {
				const from = triggerId( live );
				const to = triggerId( draft );
				changes.push( {
					section,
					text:
						from === to
							? __( 'Trigger settings changed', 'webhook-craft' )
							: sprintf(
									/* translators: 1: old trigger, 2: new trigger. */
									__( '%1$s → %2$s', 'webhook-craft' ),
									triggerName( from, catalog ),
									triggerName( to, catalog )
								),
				} );
				break;
			}
			case 'conditions': {
				const from = conditionsSummary( before );
				const to = conditionsSummary( after );
				changes.push( {
					section,
					text:
						from === to
							? __( 'Conditions changed', 'webhook-craft' )
							: sprintf(
									/* translators: 1: old summary, 2: new summary. */
									__( '%1$s → %2$s', 'webhook-craft' ),
									from,
									to
								),
				} );
				break;
			}
			case 'payload':
				changes.push( ...payloadChanges( before, after ) );
				break;
			default:
				changes.push( ...memberChanges( section, before, after ) );
		}
	}

	const known = new Set< string >( TABS );
	const others = new Set( [
		...live.entries.map( ( [ key ] ) => key ),
		...draft.entries.map( ( [ key ] ) => key ),
	] );
	for ( const key of others ) {
		if (
			! known.has( key ) &&
			! same( live.get( key ), draft.get( key ) )
		) {
			changes.push( {
				section: 'other',
				text: sprintf(
					/* translators: %s: definition member. */
					__( '%s changed', 'webhook-craft' ),
					key
				),
			} );
		}
	}

	return changes;
}
