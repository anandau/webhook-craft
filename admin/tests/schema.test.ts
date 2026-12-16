/**
 * Structural tests for schema/flow-definition.v1.schema.json against synthetic fixtures.
 * Pure data checks: no WordPress, no network.
 */
import Ajv2020 from 'ajv/dist/2020';

import schema from '../../schema/flow-definition.v1.schema.json';
import orderFlow from '../../tests/Fixtures/flows/order-pilot.v1.json';
import type { FlowDefinitionV1, PayloadNode } from '../src/types/ast';

const ajv = new Ajv2020( {
	allErrors: true,
	strict: true,
	allowUnionTypes: true,
} );
const validate = ajv.compile( schema );

function clone< T >( value: T ): T {
	return JSON.parse( JSON.stringify( value ) ) as T;
}

function baseFlow(): FlowDefinitionV1 {
	return clone( orderFlow ) as FlowDefinitionV1;
}

function withPayload( payload: unknown ): unknown {
	return { ...baseFlow(), payload };
}

describe( 'flow definition schema v1', () => {
	it( 'accepts the canonical order flow fixture (ARCHITECTURE.md §7.1)', () => {
		expect( validate( orderFlow ) ).toBe( true );
		expect( validate.errors ).toBeNull();
	} );

	it( 'accepts unconditional flows (conditions: null)', () => {
		expect( validate( { ...baseFlow(), conditions: null } ) ).toBe( true );
	} );

	it( 'requires conditions to be present rather than absent', () => {
		const flow = baseFlow() as Partial< FlowDefinitionV1 >;
		delete flow.conditions;
		expect( validate( flow ) ).toBe( false );
	} );

	it.each( [ 0, 2, '1' ] )( 'rejects schema_version %p', ( version ) => {
		expect( validate( { ...baseFlow(), schema_version: version } ) ).toBe(
			false
		);
	} );

	it( 'keeps null, false, zero, empty string, {} and [] literals distinct and valid', () => {
		const values = [ null, false, 0, '', {}, [] ];
		const payload: PayloadNode = {
			kind: 'array',
			items: values.map( ( value ) => ( { kind: 'literal', value } ) ),
		};
		expect( validate( withPayload( payload ) ) ).toBe( true );

		const roundTrip = JSON.parse( JSON.stringify( payload ) ) as {
			items: Array< { value: unknown } >;
		};
		const decoded = roundTrip.items.map( ( item ) => item.value );
		expect( decoded ).toStrictEqual( values );
		expect( Array.isArray( decoded[ 4 ] ) ).toBe( false );
		expect( Array.isArray( decoded[ 5 ] ) ).toBe( true );
	} );

	it( 'rejects a literal node without a value (missing is not null)', () => {
		expect( validate( withPayload( { kind: 'literal' } ) ) ).toBe( false );
	} );

	it( 'accepts empty object and array nodes', () => {
		expect(
			validate( withPayload( { kind: 'object', entries: [] } ) )
		).toBe( true );
		expect( validate( withPayload( { kind: 'array', items: [] } ) ) ).toBe(
			true
		);
	} );

	it.each( [ '__proto__', 'constructor', 'prototype', '' ] )(
		'rejects reserved or empty object key %p',
		( key ) => {
			const payload = {
				kind: 'object',
				entries: [ { key, value: { kind: 'literal', value: 1 } } ],
			};
			expect( validate( withPayload( payload ) ) ).toBe( false );
		}
	);

	it( 'rejects unknown node kinds and unknown members', () => {
		expect(
			validate( withPayload( { kind: 'expression', code: '1+1' } ) )
		).toBe( false );
		expect(
			validate(
				withPayload( { kind: 'field', ref: 'order.number', eval: 'x' } )
			)
		).toBe( false );
	} );

	it.each( [
		'order..number',
		'Order.number',
		'order.number()',
		'order[0]',
		'$order',
	] )( 'rejects malformed field reference %p', ( ref ) => {
		expect( validate( withPayload( { kind: 'field', ref } ) ) ).toBe(
			false
		);
	} );

	it( 'requires default_value only with on_missing "default"', () => {
		const base = { kind: 'field', ref: 'order.billing.phone' };
		expect(
			validate( withPayload( { ...base, on_missing: 'default' } ) )
		).toBe( false );
		expect(
			validate(
				withPayload( {
					...base,
					on_missing: 'default',
					default_value: null,
				} )
			)
		).toBe( true );
		expect(
			validate( withPayload( { ...base, default_value: 'x' } ) )
		).toBe( false );
		expect(
			validate( withPayload( { ...base, on_missing: 'omit' } ) )
		).toBe( true );
	} );

	it( 'caps transforms per node at 12', () => {
		const transform = { id: 'text.trim', options: {} };
		const node = ( count: number ) => ( {
			kind: 'field',
			ref: 'order.number',
			transforms: Array.from( { length: count }, () => transform ),
		} );
		expect( validate( withPayload( node( 12 ) ) ) ).toBe( true );
		expect( validate( withPayload( node( 13 ) ) ) ).toBe( false );
	} );

	it( 'rejects non-HTTPS, fragment and oversized destination URLs', () => {
		for ( const url of [
			'http://example.com/hook',
			'https://example.com/hook#frag',
			'ftp://example.com',
			`https://example.com/${ 'a'.repeat( 2048 ) }`,
		] ) {
			const flow = baseFlow();
			flow.destination.url = url;
			expect( validate( flow ) ).toBe( false );
		}
	} );

	it( 'rejects CR/LF in header values and invalid header names', () => {
		const flow = baseFlow();
		flow.destination.headers = [
			{ name: 'X-Test', value: 'a\r\nInjected: 1' },
		];
		expect( validate( flow ) ).toBe( false );

		flow.destination.headers = [ { name: 'Bad Header', value: 'a' } ];
		expect( validate( flow ) ).toBe( false );
	} );

	it( 'requires GET requests to have no body', () => {
		const flow = baseFlow();
		flow.destination.method = 'GET';
		expect( validate( flow ) ).toBe( false );
		flow.destination.body_format = 'none';
		expect( validate( flow ) ).toBe( true );
	} );

	it( 'never accepts inline secrets in authentication', () => {
		const flow = baseFlow() as unknown as {
			destination: { authentication: Record< string, unknown > };
		};
		flow.destination.authentication = {
			type: 'bearer',
			token: 'not-a-real-secret',
		};
		expect( validate( flow ) ).toBe( false );

		flow.destination.authentication = {
			type: 'bearer',
			credential: 'cred_alias',
		};
		expect( validate( flow ) ).toBe( true );
	} );

	it( 'bounds delivery attempts and timeout', () => {
		for ( const attempts of [ 0, 9 ] ) {
			const flow = baseFlow();
			flow.delivery.max_attempts = attempts;
			expect( validate( flow ) ).toBe( false );
		}
		const flow = baseFlow();
		flow.destination.timeout_seconds = 31;
		expect( validate( flow ) ).toBe( false );
	} );

	it( 'accepts nested condition groups and unary rules', () => {
		const flow = baseFlow();
		flow.conditions = {
			kind: 'group',
			mode: 'any',
			children: [
				{
					kind: 'group',
					mode: 'all',
					children: [
						{
							kind: 'rule',
							left: {
								kind: 'field',
								ref: 'order.payment_method',
							},
							operator: 'equals',
							right: { kind: 'literal', value: 'cod' },
						},
					],
				},
				{
					kind: 'rule',
					left: { kind: 'field', ref: 'order.paid_at' },
					operator: 'exists',
				},
			],
		};
		expect( validate( flow ) ).toBe( true );
	} );
} );
