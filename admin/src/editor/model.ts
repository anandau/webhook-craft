/**
 * The editor's view of a flow definition: an exact JSON tree (`JsonObject`), with helpers
 * for the members the 3C1 tabs edit. Everything else in the tree, known or not, is kept as
 * it was read, so saving never drops or reorders what this screen does not show.
 */

/**
 * Internal dependencies
 */
import type { ErrorDetail } from '../api/client';
import type { Catalog } from '../api/flows';
import { JsonObject, parseJson, valueAt } from '../json/strict';
import type { JsonValue } from '../json/strict';

export type TabName =
	'trigger' | 'conditions' | 'payload' | 'destination' | 'delivery';

export const TABS: readonly TabName[] = [
	'trigger',
	'conditions',
	'payload',
	'destination',
	'delivery',
];

/**
 * The tab that shows the member a JSON pointer names, or null for the definition as a whole.
 *
 * @param pointer RFC 6901 pointer.
 */
export function tabOf( pointer: string ): TabName | null {
	const head = pointer.split( '/' )[ 1 ] ?? '';
	return ( TABS as readonly string[] ).includes( head )
		? ( head as TabName )
		: null;
}

/**
 * Issues grouped by tab; issues of the definition as a whole are under `general`.
 *
 * @param issues Issues.
 */
export function issuesByTab(
	issues: readonly ErrorDetail[]
): Record< TabName | 'general', ErrorDetail[] > {
	const grouped: Record< TabName | 'general', ErrorDetail[] > = {
		general: [],
		trigger: [],
		conditions: [],
		payload: [],
		destination: [],
		delivery: [],
	};
	for ( const issue of issues ) {
		grouped[ tabOf( issue.pointer ) ?? 'general' ].push( issue );
	}

	return grouped;
}

/**
 * A new flow's starting definition: no trigger chosen yet, an empty object payload, an empty
 * destination URL and the catalog's default limits. It is a draft: it has issues (no trigger,
 * no URL) until the administrator fills it in.
 *
 * @param catalog Catalog.
 */
export function starterDefinition( catalog: Catalog ): JsonObject {
	// The catalog only supplies the default limits: no trigger is preselected.
	return new JsonObject( [
		[ 'schema_version', catalog.schemaVersion ],
		[
			'trigger',
			new JsonObject( [
				[ 'id', '' ],
				[ 'options', new JsonObject() ],
			] ),
		],
		[ 'conditions', null ],
		[
			'payload',
			new JsonObject( [
				[ 'kind', 'object' ],
				[ 'entries', [] ],
			] ),
		],
		[
			'destination',
			new JsonObject( [
				[ 'url', '' ],
				[ 'method', 'POST' ],
				[ 'body_format', 'json' ],
				[ 'headers', [] ],
				[ 'query', [] ],
				[ 'authentication', new JsonObject( [ [ 'type', 'none' ] ] ) ],
				[ 'timeout_seconds', catalog.limits.default_timeout ?? 15 ],
			] ),
		],
		[
			'delivery',
			new JsonObject( [
				[ 'max_attempts', catalog.limits.default_attempts ?? 5 ],
				[ 'retry_mode', 'safe_only' ],
				[ 'missing_value_policy', 'error' ],
			] ),
		],
	] );
}

/**
 * The definition text read from the server as a tree, or null when it is not an object
 * this editor can hold exactly.
 *
 * @param source Definition text.
 */
export function readDefinition( source: string ): JsonObject | null {
	try {
		const value = parseJson( source );
		return value instanceof JsonObject ? value : null;
	} catch {
		return null;
	}
}

export function text( root: JsonObject, pointer: string ): string {
	const value = valueAt( root, pointer );
	return typeof value === 'string' ? value : '';
}

export function integer( root: JsonObject, pointer: string ): number | null {
	const value = valueAt( root, pointer );
	return typeof value === 'number' ? value : null;
}

export function object( root: JsonObject, pointer: string ): JsonObject {
	const value = valueAt( root, pointer );
	return value instanceof JsonObject ? value : new JsonObject();
}

export function array( root: JsonObject, pointer: string ): JsonValue[] {
	const value = valueAt( root, pointer );
	return Array.isArray( value ) ? value : [];
}

export interface HeaderRow {
	name: string;
	value: string;
}

/**
 * The destination headers as rows. Members other than `name` and `value` are not part of
 * the schema; a row's other members would be lost, so rows are read as the schema defines.
 *
 * @param root Definition.
 */
export function headers( root: JsonObject ): HeaderRow[] {
	return array( root, '/destination/headers' ).map( ( entry ) => ( {
		name:
			entry instanceof JsonObject &&
			typeof entry.get( 'name' ) === 'string'
				? ( entry.get( 'name' ) as string )
				: '',
		value:
			entry instanceof JsonObject &&
			typeof entry.get( 'value' ) === 'string'
				? ( entry.get( 'value' ) as string )
				: '',
	} ) );
}

export function headerValues( rows: readonly HeaderRow[] ): JsonValue[] {
	return rows.map(
		( row ) =>
			new JsonObject( [
				[ 'name', row.name ],
				[ 'value', row.value ],
			] )
	);
}
