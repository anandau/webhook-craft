/**
 * When DataViews cannot render, the list falls back to a plain table with the same flows
 * and paging (ADR-0022 §5).
 */
import { FlowsList } from '../src/screens/FlowsList';
import {
	button,
	click,
	fakeClient,
	flowSummary,
	flush,
	render,
} from './support';

jest.mock( '@wordpress/dataviews/wp', () => ( {
	DataViews: () => {
		throw new Error( 'DataViews unavailable' );
	},
} ) );

describe( 'flows list fallback', () => {
	it( 'shows the same flows and pages through them', async () => {
		const errors = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		const client = fakeClient( {
			'GET flows': ( sent: { query?: Record< string, unknown > } ) => ( {
				items: [
					flowSummary( {
						name: `Page ${ String( sent.query?.page ) }`,
					} ),
				],
				total: 40,
				total_pages: 2,
			} ),
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ [] } />
		);
		await flush();

		expect(
			container.querySelector( '.webhook-craft-fallback-table table' )
		).not.toBeNull();
		expect( container.textContent ).toContain( 'Page 1' );
		expect( container.textContent ).toContain( 'Page 1 of 2' );

		await click( button( container, 'Next' ) );
		expect( container.textContent ).toContain( 'Page 2' );
		expect( client.sent[ client.sent.length - 1 ]?.query ).toMatchObject( {
			page: 2,
		} );
		unmount();
		errors.mockRestore();
	} );
} );
