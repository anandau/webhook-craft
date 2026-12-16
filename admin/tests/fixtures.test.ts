/**
 * Consistency checks between the synthetic order sample, the canonical flow and the
 * expected pilot payload (ARCHITECTURE.md §16 A). The compiler that produces the payload is
 * Phase 1; these tests pin the fixture contract it must satisfy.
 */
import expected from '../../tests/Fixtures/expected/order-pilot.payload.json';
import sample from '../../tests/Fixtures/samples/order-1042.synthetic.json';
import orderFlow from '../../tests/Fixtures/flows/order-pilot.v1.json';
import type { FlowDefinitionV1, PayloadNode } from '../src/types/ast';

function fieldRefs( node: PayloadNode, out: Set< string > ): Set< string > {
	switch ( node.kind ) {
		case 'field':
			out.add( node.ref );
			break;
		case 'object':
			node.entries.forEach( ( entry ) => fieldRefs( entry.value, out ) );
			break;
		case 'array':
			node.items.forEach( ( item ) => fieldRefs( item, out ) );
			break;
		case 'map':
			fieldRefs( node.source, out );
			fieldRefs( node.body, out );
			break;
		case 'filter':
			fieldRefs( node.source, out );
			break;
		default:
			break;
	}
	return out;
}

describe( 'pilot fixtures', () => {
	const flow = orderFlow as FlowDefinitionV1;
	const fields = sample.fields as Record< string, unknown >;

	it( 'is explicitly synthetic and uses the fictional example.com endpoint', () => {
		expect( sample.synthetic ).toBe( true );
		expect( new URL( flow.destination.url ).hostname ).toBe(
			'example.com'
		);
	} );

	it( 'provides every root field the flow references', () => {
		const roots = [ ...fieldRefs( flow.payload, new Set() ) ].filter(
			( ref ) => ! ref.startsWith( 'item.' ) && ref !== 'index'
		);
		expect( roots.length ).toBeGreaterThan( 0 );
		for ( const ref of roots ) {
			expect( Object.prototype.hasOwnProperty.call( fields, ref ) ).toBe(
				true
			);
		}
	} );

	it( 'keeps money as decimal strings and order numbers as strings', () => {
		expect( fields[ 'order.total' ] ).toBe( '849.00' );
		expect( fields[ 'order.number' ] ).toBe( '1042' );
		expect( expected.total ).toBe( '849.00' );
		expect( expected.order_number ).toBe( '1042' );
	} );

	it( 'distinguishes null from missing in the sample', () => {
		expect( fields[ 'order.paid_at' ] ).toBeNull();
		expect( 'order.shipping.phone' in fields ).toBe( false );
		const items = fields[ 'order.items' ] as Array<
			Record< string, unknown >
		>;
		expect( items[ 1 ]?.sku ).toBeNull();
	} );

	it( 'line item totals add up to the order total', () => {
		const items = fields[ 'order.items' ] as Array< { total: string } >;
		const paise = items.reduce(
			( sum, item ) => sum + Number( item.total.replace( '.', '' ) ),
			0
		);
		expect( paise ).toBe( 84900 );
	} );

	it( 'expects integer quantities and a newline-joined summary', () => {
		expect( expected.items ).toStrictEqual( [
			{ name: 'Ker Sangri Pickle', qty: 2 },
			{ name: 'Lahsun Chutney', qty: 1 },
		] );
		expect( expected.product_summary ).toBe(
			'Ker Sangri Pickle × 2\nLahsun Chutney × 1'
		);
		expect( expected.phone ).toBe( '+919876543210' );
	} );
} );
