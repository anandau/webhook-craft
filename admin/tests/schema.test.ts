/**
 * Structural tests for schema/flow-definition.v1.schema.json against synthetic fixtures.
 * Pure data checks: no WordPress, no network.
 */
import Ajv2020 from 'ajv/dist/2020';

import schema from '../../schema/flow-definition.v1.schema.json';
import orderFlow from '../../tests/Fixtures/flows/order-pilot.v1.json';
import urlParity from '../../tests/Fixtures/schema-parity/destination-urls.json';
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

	describe( 'destination URL parity with the PHP validator (shared fixture)', () => {
		it.each( urlParity.accepted )( 'accepts %j', ( url ) => {
			const flow = baseFlow();
			flow.destination.url = url;
			expect( validate( flow ) ).toBe( true );
		} );

		it.each( urlParity.rejected )( 'rejects %j', ( url ) => {
			const flow = baseFlow();
			flow.destination.url = url;
			expect( validate( flow ) ).toBe( false );
		} );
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

	describe( 'publishable condition groups (finding: empty groups)', () => {
		const rule = {
			kind: 'rule',
			left: { kind: 'field', ref: 'order.payment_method' },
			operator: 'equals',
			right: { kind: 'literal', value: 'cod' },
		};

		it( 'rejects an empty top-level group', () => {
			expect(
				validate( {
					...baseFlow(),
					conditions: { kind: 'group', mode: 'all', children: [] },
				} )
			).toBe( false );
		} );

		it( 'rejects an empty nested group', () => {
			expect(
				validate( {
					...baseFlow(),
					conditions: {
						kind: 'group',
						mode: 'any',
						children: [
							rule,
							{ kind: 'group', mode: 'all', children: [] },
						],
					},
				} )
			).toBe( false );
		} );

		it( 'rejects an empty filter condition group', () => {
			const filter = ( children: unknown[] ) => ( {
				kind: 'filter',
				source: { kind: 'field', ref: 'order.items' },
				condition: { kind: 'group', mode: 'all', children },
			} );
			expect( validate( withPayload( filter( [] ) ) ) ).toBe( false );
			expect( validate( withPayload( filter( [ rule ] ) ) ) ).toBe(
				true
			);
		} );

		it( 'keeps conditions: null as the unconditional form', () => {
			expect( validate( { ...baseFlow(), conditions: null } ) ).toBe(
				true
			);
		} );
	} );

	describe( 'recursive reserved keys in configuration JSON', () => {
		// JSON.parse creates own "__proto__" properties, exactly like a decoded import.
		const parsed = ( json: string ): unknown => JSON.parse( json );

		it.each( [ '__proto__', 'constructor', 'prototype' ] )(
			'rejects %p at any depth in literal values, default values and options',
			( key ) => {
				const nested = parsed(
					`{"outer":[{"ok":1},{"${ key }":{"polluted":true}}]}`
				);

				expect(
					validate(
						withPayload( { kind: 'literal', value: nested } )
					)
				).toBe( false );

				expect(
					validate(
						withPayload( {
							kind: 'field',
							ref: 'order.billing.phone',
							on_missing: 'default',
							default_value: nested,
						} )
					)
				).toBe( false );

				const flow = baseFlow() as unknown as {
					trigger: { options: unknown };
				};
				flow.trigger.options = { filter: nested };
				expect( validate( flow ) ).toBe( false );
			}
		);

		it( 'accepts legitimate nested objects and arrays, including numeric and look-alike keys', () => {
			const value = parsed(
				'{"0":"zero","1042":{"items":[1,[2,{"1043":null}],{}]},"":[],' +
					'"constructor_name":"x","__proto__x":"y","prototypes":[true,false]}'
			);

			expect(
				validate( withPayload( { kind: 'literal', value } ) )
			).toBe( true );

			const flow = baseFlow() as unknown as {
				trigger: { options: unknown };
			};
			flow.trigger.options = { mapping: value };
			expect( validate( flow ) ).toBe( true );
		} );
	} );

	describe( 'numeric precision contract (ADR-0009)', () => {
		const literal = ( value: unknown ) =>
			validate( withPayload( { kind: 'literal', value } ) );

		it( 'accepts integers up to the JavaScript safe boundary', () => {
			expect( literal( Number.MAX_SAFE_INTEGER ) ).toBe( true );
			expect( literal( Number.MIN_SAFE_INTEGER ) ).toBe( true );
			expect( literal( 0 ) ).toBe( true );
		} );

		it( 'rejects integers beyond the safe boundary', () => {
			expect( literal( Number.MAX_SAFE_INTEGER + 1 ) ).toBe( false );
			expect( literal( Number.MIN_SAFE_INTEGER - 1 ) ).toBe( false );
			expect( literal( [ 1, { id: 2 ** 60 } ] ) ).toBe( false );
		} );

		it( 'rejects fractional numbers at any depth', () => {
			expect( literal( 0.5 ) ).toBe( false );
			expect( literal( { total: 849.0 + 0.01 } ) ).toBe( false );

			const flow = baseFlow() as unknown as {
				trigger: { options: Record< string, unknown > };
			};
			flow.trigger.options = { threshold: 500.5 };
			expect( validate( flow ) ).toBe( false );
		} );

		it( 'carries decimals and large identifiers as exact strings', () => {
			expect(
				literal( {
					total: '849.00',
					id: '9223372036854775807',
					negative: '-0.01',
				} )
			).toBe( true );
		} );

		it( 'mirrors the PHP FlowSchema safe-integer constants', () => {
			const jsonValue = (
				schema as unknown as {
					$defs: { jsonValue: { minimum: number; maximum: number } };
				}
			 ).$defs.jsonValue;
			expect( jsonValue.maximum ).toBe( Number.MAX_SAFE_INTEGER );
			expect( jsonValue.minimum ).toBe( Number.MIN_SAFE_INTEGER );
		} );
	} );
} );
