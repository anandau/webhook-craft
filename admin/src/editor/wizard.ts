/**
 * The add-flow wizard's model: its steps, the fields its payload step offers, the payload
 * those choices make, and the starter examples on the empty flows screen.
 */

/**
 * Internal dependencies
 */
import type { Catalog } from '../api/flows';
import { JsonObject, parseJson } from '../json/strict';
import type { TabName } from './model';
import { rootScope } from './scope';
import type { ScopeField } from './scope';

export type WizardStep = TabName | 'review';

export const WIZARD_STEPS: readonly WizardStep[] = [
	'trigger',
	'conditions',
	'payload',
	'destination',
	'delivery',
	'review',
];

/**
 * The fields the payload step offers: the trigger's single values. Lists and objects are
 * built in the editor, where their items can be chosen.
 *
 * @param catalog Catalog.
 * @param trigger Trigger ID.
 */
export function offeredFields(
	catalog: Catalog,
	trigger: string
): ScopeField[] {
	return rootScope( catalog, trigger ).fields.filter(
		( field ) => field.type !== 'array' && field.type !== 'object'
	);
}

/**
 * The fields ticked at first: every offered field that is not personal data. Personal data
 * is sent only when the administrator ticks it.
 *
 * @param fields Offered fields.
 */
export function defaultSelection( fields: readonly ScopeField[] ): string[] {
	return fields
		.filter( ( field ) => field.sensitivity !== 'personal' )
		.map( ( field ) => field.ref );
}

/**
 * The key each offered field is sent as: its reference without the provider, with dots as
 * underscores (`billing_email` for `order.billing.email`), or with the provider when another
 * field would have the same key (`event_id` and `order_id`). Keys do not change with the
 * fields ticked.
 *
 * @param fields Offered fields.
 */
export function payloadKeys(
	fields: readonly ScopeField[]
): ReadonlyMap< string, string > {
	const short = ( ref: string ) => {
		const parts = ref.split( '.' );
		return parts.length > 1 ? parts.slice( 1 ).join( '_' ) : ref;
	};
	const counts = new Map< string, number >();
	for ( const field of fields ) {
		const key = short( field.ref );
		counts.set( key, ( counts.get( key ) ?? 0 ) + 1 );
	}

	const used = new Set< string >();
	const keys = new Map< string, string >();
	for ( const field of fields ) {
		const base =
			( counts.get( short( field.ref ) ) ?? 0 ) > 1
				? field.ref.split( '.' ).join( '_' )
				: short( field.ref );
		let key = base;
		for ( let n = 2; used.has( key ); n++ ) {
			key = `${ base }_${ n }`;
		}
		used.add( key );
		keys.set( field.ref, key );
	}

	return keys;
}

/**
 * An object payload of the chosen fields, in the order offered, each under its key.
 *
 * @param fields   Offered fields.
 * @param selected Chosen field references.
 * @param omit     Whether a field without a value is left out, for checking which
 *                 fields a sample has.
 */
export function payloadOf(
	fields: readonly ScopeField[],
	selected: readonly string[],
	omit = false
): JsonObject {
	const keys = payloadKeys( fields );
	const entries = fields
		.filter( ( field ) => selected.includes( field.ref ) )
		.map( ( field ) => {
			const value: Array< [ string, string ] > = [
				[ 'kind', 'field' ],
				[ 'ref', field.ref ],
			];
			if ( omit ) {
				value.push( [ 'on_missing', 'omit' ] );
			}

			return new JsonObject( [
				[ 'key', keys.get( field.ref ) ?? field.ref ],
				[ 'value', new JsonObject( value ) ],
			] );
		} );

	return new JsonObject( [
		[ 'kind', 'object' ],
		[ 'entries', entries ],
	] );
}

/**
 * The fields a payload text lacks: those the sample has no value for.
 *
 * @param fields  Offered fields.
 * @param payload Payload JSON text of a preview where missing fields are left out.
 */
export function missingFields(
	fields: readonly ScopeField[],
	payload: string
): string[] {
	let value;
	try {
		value = parseJson( payload );
	} catch {
		return [];
	}
	if ( ! ( value instanceof JsonObject ) ) {
		return [];
	}
	const keys = payloadKeys( fields );

	return fields
		.filter( ( field ) => ! value.has( keys.get( field.ref ) ?? '' ) )
		.map( ( field ) => field.ref );
}

/**
 * A copy of the definition that the server can preview before a destination is set: the
 * payload as chosen, every event matching, and a placeholder address. A preview never sends.
 *
 * @param root Definition.
 */
export function payloadPreviewDefinition( root: JsonObject ): JsonObject {
	const destination = root.get( 'destination' );
	const base =
		destination instanceof JsonObject ? destination : new JsonObject();

	return root
		.with( 'conditions', null )
		.with(
			'destination',
			base
				.with( 'url', 'https://example.com/webhook' )
				.with(
					'authentication',
					new JsonObject( [ [ 'type', 'none' ] ] )
				)
		);
}

export interface Starter {
	trigger: string;
	title: string;
	text: string;
}

/**
 * Starter examples whose trigger this site offers; each opens the wizard with it chosen.
 *
 * @param catalog          Catalog.
 * @param catalog.triggers Triggers this site offers.
 * @param starters         Examples to offer.
 */
export function availableStarters(
	catalog: { readonly triggers: readonly Catalog[ 'triggers' ][ number ][] },
	starters: readonly Starter[]
): Starter[] {
	return starters.filter( ( starter ) =>
		catalog.triggers.some( ( entry ) => entry.id === starter.trigger )
	);
}
