import { parseRoute, routeSearch } from '../src/router';

describe( 'routes', () => {
	it( 'reads the view from the query string', () => {
		expect( parseRoute( '?page=webhook-craft' ) ).toEqual( {
			view: 'flows',
		} );
		expect( parseRoute( '?page=webhook-craft&view=flow&flow=12' ) ).toEqual(
			{ view: 'flow', id: 12 }
		);
		expect( parseRoute( '?view=flow&flow=-1' ) ).toEqual( {
			view: 'flows',
		} );
		expect( parseRoute( '?view=flow&flow=1e3' ) ).toEqual( {
			view: 'flows',
		} );
		expect( parseRoute( '?view=status' ) ).toEqual( { view: 'status' } );
		expect( parseRoute( '?view=unknown' ) ).toEqual( { view: 'flows' } );
	} );

	it( 'writes the view and keeps the admin page parameter', () => {
		expect(
			routeSearch( '?page=webhook-craft', { view: 'flow', id: 4 } )
		).toBe( '?page=webhook-craft&view=flow&flow=4' );
		expect(
			routeSearch( '?page=webhook-craft&view=flow&flow=4', {
				view: 'flows',
			} )
		).toBe( '?page=webhook-craft' );
	} );
} );
