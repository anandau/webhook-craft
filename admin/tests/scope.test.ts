/**
 * Internal dependencies
 */
import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { remapDrafts } from '../src/editor/drafts';
import type { Draft } from '../src/editor/drafts';
import {
	itemScope,
	nodeType,
	operatorsFor,
	rootScope,
	scopeFields,
	transformersFor,
	typeLabel,
} from '../src/editor/scope';
import { parseJson, JsonObject } from '../src/json/strict';
import { builderCatalog } from './builder-catalog';
import { fakeClient } from './support';

async function load(): Promise< Catalog > {
	return getCatalog( fakeClient( { 'GET catalog': builderCatalog } ) );
}

function node( json: string ): JsonObject {
	const value = parseJson( json );
	if ( ! ( value instanceof JsonObject ) ) {
		throw new Error( 'Not an object.' );
	}
	return value;
}

describe( 'catalog parsing for the builders', () => {
	it( 'reads providers, item schemas, transformers and operators', async () => {
		const catalog = await load();
		expect( catalog.triggers[ 0 ]?.providers ).toEqual( [
			'wp.post',
			'wp.site',
		] );
		const lines = catalog.providers[ 0 ]?.fields[ 4 ];
		expect( lines?.itemType ).toBe( 'object' );
		expect( lines?.itemSchema?.map( ( field ) => field.id ) ).toEqual( [
			'sku',
			'qty',
		] );
		expect( catalog.providers[ 0 ]?.fields[ 0 ]?.itemSchema ).toBeNull();
		expect( catalog.transformers[ 2 ] ).toMatchObject( {
			id: 'type.integer',
			acceptedTypes: [ 'string', 'integer' ],
			outputTypes: [ 'integer' ],
		} );
		expect( catalog.operators[ 4 ] ).toMatchObject( {
			id: 'exists',
			relation: 'none',
		} );
	} );

	it( 'tolerates a catalog without them', async () => {
		const catalog = await getCatalog(
			fakeClient( { 'GET catalog': { triggers: [ { id: 'x' } ] } } )
		);
		expect( catalog.providers ).toEqual( [] );
		expect( catalog.transformers ).toEqual( [] );
		expect( catalog.operators ).toEqual( [] );
		expect( catalog.triggers[ 0 ]?.providers ).toEqual( [] );
	} );
} );

describe( 'builder scope', () => {
	it( "offers only the fields of the trigger's providers", async () => {
		const scope = rootScope( await load(), 'wp.post.published' );
		expect( scope.fields.map( ( field ) => field.ref ) ).toEqual( [
			'post.title',
			'post.id',
			'post.excerpt',
			'post.author_email',
			'post.lines',
			'site.name',
		] );
		expect( scope.fields[ 5 ]?.group ).toBe( 'Site' );
		expect( rootScope( await load(), 'unknown' ).fields ).toEqual( [] );
	} );

	it( 'adds the item, its fields and the index inside a map or filter', async () => {
		const catalog = await load();
		const root = rootScope( catalog, 'wp.post.published' );
		const source = nodeType(
			node( '{"kind":"field","ref":"post.lines"}' ),
			root,
			catalog
		);
		const inner = itemScope( root, source );
		const fields = scopeFields( inner, 'Current item' );
		expect( fields.slice( 0, 4 ).map( ( field ) => field.ref ) ).toEqual( [
			'item',
			'index',
			'item.sku',
			'item.qty',
		] );
		expect( fields[ 3 ] ).toMatchObject( {
			type: 'integer',
			group: 'Current item',
		} );
		expect( fields.length ).toBe( 10 );
		expect(
			nodeType(
				node( '{"kind":"field","ref":"item.qty"}' ),
				inner,
				catalog
			).type
		).toBe( 'integer' );
		// Outside a map, item fields are not in scope.
		expect(
			nodeType(
				node( '{"kind":"field","ref":"item.qty"}' ),
				root,
				catalog
			).type
		).toBeNull();
	} );

	it( 'follows types through literals, kinds and transformers', async () => {
		const catalog = await load();
		const scope = rootScope( catalog, 'wp.post.published' );
		const type = ( json: string, steps?: number ) =>
			nodeType( node( json ), scope, catalog, steps );

		expect( type( '{"kind":"literal","value":"12.50"}' ).type ).toBe(
			'string'
		);
		expect( type( '{"kind":"literal","value":3}' ).type ).toBe( 'integer' );
		expect( type( '{"kind":"literal","value":null}' ).type ).toBe( 'null' );
		expect( type( '{"kind":"literal","value":false}' ).type ).toBe(
			'boolean'
		);
		expect( type( '{"kind":"template","template":"x"}' ).type ).toBe(
			'string'
		);
		expect( type( '{"kind":"object","entries":[]}' ).type ).toBe(
			'object'
		);

		const chain =
			'{"kind":"field","ref":"post.title","transforms":[{"id":"text.upper","options":{}},{"id":"type.integer","options":{}},{"id":"value.map","options":{}}]}';
		expect( type( chain, 0 ).type ).toBe( 'string' );
		expect( type( chain, 2 ).type ).toBe( 'integer' );
		// Several output types: unknown, but it may be null.
		expect( type( chain ) ).toMatchObject( { type: null, nullable: true } );

		const filtered = type(
			'{"kind":"filter","source":{"kind":"field","ref":"post.lines"},"condition":{"kind":"group","mode":"all","children":[]}}'
		);
		expect( filtered.type ).toBe( 'array' );
		expect( filtered.itemSchema?.length ).toBe( 2 );

		expect(
			typeLabel( type( '{"kind":"field","ref":"post.excerpt"}' ) )
		).toBe( 'string or null' );
		expect(
			typeLabel( type( '{"kind":"field","ref":"post.lines"}' ) )
		).toBe( 'array of object' );
		expect( typeLabel( type( '{"kind":"field","ref":"nope"}' ) ) ).toBe(
			'any'
		);
	} );

	it( 'filters transformers and operators by type', async () => {
		const catalog = await load();
		const scope = rootScope( catalog, 'wp.post.published' );
		const ids = ( list: Array< { id: string } > ) =>
			list.map( ( entry ) => entry.id );
		const of = ( ref: string ) =>
			nodeType(
				node( `{"kind":"field","ref":"${ ref }"}` ),
				scope,
				catalog
			);

		expect( ids( transformersFor( catalog, of( 'post.id' ) ) ) ).toEqual( [
			'type.integer',
			'value.map',
		] );
		expect( ids( transformersFor( catalog, of( 'post.lines' ) ) ) ).toEqual(
			[ 'collection.count', 'collection.join' ]
		);
		expect(
			ids( transformersFor( catalog, of( 'unknown' ) ) ).length
		).toBe( 7 );

		expect( ids( operatorsFor( catalog, of( 'post.id' ) ) ) ).toEqual( [
			'equals',
			'greater_than',
			'in',
			'exists',
		] );
		// A nullable string also takes the operators for null.
		expect( ids( operatorsFor( catalog, of( 'post.excerpt' ) ) ) ).toEqual(
			[ 'equals', 'starts_with', 'in', 'exists', 'is_null' ]
		);
	} );
} );

describe( 'draft remapping', () => {
	const draft = ( text: string ): Draft => ( {
		text,
		error: 'bad',
		accepted: null,
	} );

	it( 'moves the drafts of a row with the row', () => {
		const drafts = new Map( [
			[ 'payload/tree/items/0/value', draft( 'a' ) ],
			[ 'payload/tree/items/1', draft( 'b' ) ],
			[ 'payload/tree/items/10/value', draft( 'c' ) ],
			[ 'payload/tree/other', draft( 'd' ) ],
			[ 'payload/tree/items', draft( 'e' ) ],
		] );
		const swapped = remapDrafts(
			drafts,
			'payload/tree/items',
			( index ) => {
				if ( index === 0 ) {
					return 1;
				}
				return index === 1 ? 0 : index;
			}
		);
		expect( Object.fromEntries( swapped ) ).toEqual( {
			'payload/tree/items/1/value': draft( 'a' ),
			'payload/tree/items/0': draft( 'b' ),
			'payload/tree/items/10/value': draft( 'c' ),
			'payload/tree/other': draft( 'd' ),
			'payload/tree/items': draft( 'e' ),
		} );
	} );

	it( 'forgets the drafts of a removed row and shifts the rest', () => {
		const drafts = new Map( [
			[ 'conditions/tree/children/0/left', draft( 'a' ) ],
			[ 'conditions/tree/children/1/left', draft( 'b' ) ],
			[ 'conditions/tree/children/2/right/value', draft( 'c' ) ],
		] );
		const removed = remapDrafts(
			drafts,
			'conditions/tree/children',
			( index ) => {
				if ( index === 1 ) {
					return null;
				}
				return index > 1 ? index - 1 : index;
			}
		);
		expect( Object.fromEntries( removed ) ).toEqual( {
			'conditions/tree/children/0/left': draft( 'a' ),
			'conditions/tree/children/1/right/value': draft( 'c' ),
		} );
	} );

	it( 'returns the same map when no draft is under the list', () => {
		const drafts = new Map( [ [ 'payload', draft( 'x' ) ] ] );
		expect( remapDrafts( drafts, 'payload/tree/items', () => null ) ).toBe(
			drafts
		);
	} );
} );
