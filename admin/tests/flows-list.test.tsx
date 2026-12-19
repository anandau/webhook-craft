import { act } from 'react';

import { parseFlowSummary } from '../src/api/flows';
import {
	FlowsList,
	activityLabel,
	normalizeView,
	queryOf,
	statusLabel,
} from '../src/screens/FlowsList';
import {
	button,
	click,
	fakeClient,
	flowSummary,
	flush,
	render,
} from './support';

const triggers = [
	{
		id: 'wp.post.published',
		label: 'Post published',
		description: '',
		source: 'wp',
		optionsSchema: {},
		providers: [],
	},
];

describe( 'flows list', () => {
	afterEach( () => {
		window.history.replaceState( null, '', '/' );
	} );

	it( 'asks the server for the page, search, filters and order the view shows', () => {
		expect(
			queryOf( {
				type: 'table',
				page: 2,
				perPage: 20,
				search: 'order',
				sort: { field: 'name', direction: 'asc' },
				filters: [
					{ field: 'status', operator: 'is', value: 'enabled' },
					{
						field: 'trigger',
						operator: 'is',
						value: 'wp.post.published',
					},
				],
			} )
		).toEqual( {
			page: 2,
			perPage: 20,
			search: 'order',
			orderby: 'name',
			enabled: true,
			trigger: 'wp.post.published',
		} );
		expect( queryOf( { type: 'table' } ) ).toEqual( {
			page: 1,
			perPage: 20,
			orderby: 'updated',
		} );
	} );

	it( 'offers only the orders the server has: names A to Z, latest updated first', () => {
		expect(
			normalizeView( {
				type: 'table',
				sort: { field: 'name', direction: 'desc' },
			} ).sort
		).toEqual( { field: 'name', direction: 'asc' } );
		expect(
			normalizeView( {
				type: 'table',
				sort: { field: 'updated', direction: 'asc' },
			} ).sort
		).toEqual( { field: 'updated', direction: 'desc' } );
		expect(
			normalizeView( {
				type: 'table',
				sort: { field: 'trigger', direction: 'asc' },
			} ).sort
		).toEqual( { field: 'updated', direction: 'desc' } );
	} );

	it( 'labels state and recent deliveries', () => {
		const draft = parseFlowSummary( flowSummary() );
		expect( statusLabel( draft ) ).toBe( 'Draft only' );
		expect( activityLabel( draft ) ).toBe( 'None' );

		const live = parseFlowSummary(
			flowSummary( {
				enabled: true,
				active_revision: {
					id: 1,
					revision_no: 1,
					trigger_id: 'wp.post.published',
				},
				deliveries: {
					recent_days: 7,
					counts: { delivered: 4, failed: 1 },
					last_at: null,
				},
			} )
		);
		expect( statusLabel( live ) ).toBe( 'Enabled' );
		expect( activityLabel( live ) ).toBe( '5 deliveries, 1 not delivered' );
		expect(
			activityLabel(
				parseFlowSummary( flowSummary( { deliveries: null } ) )
			)
		).toBe( 'Unknown' );
	} );

	it( 'shows the flows in DataViews and opens one', async () => {
		const client = fakeClient( {
			'GET flows': {
				items: [
					flowSummary( {
						enabled: true,
						destination_host: 'hooks.example.com',
						active_revision: {
							id: 1,
							revision_no: 2,
							trigger_id: 'wp.post.published',
						},
					} ),
				],
				total: 1,
				total_pages: 1,
			},
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		expect(
			container.querySelector( '.dataviews-wrapper' )
		).not.toBeNull();
		expect( container.textContent ).toContain( 'Order sync' );
		expect( container.textContent ).toContain( 'hooks.example.com' );
		expect( container.textContent ).toContain( 'Post published' );
		expect( client.sent[ 0 ] ).toMatchObject( {
			method: 'GET',
			path: 'flows',
			query: { page: 1, per_page: 20, orderby: 'updated' },
		} );

		await click( button( container, 'Order sync' ) );
		expect( window.location.search ).toBe( '?view=flow&flow=7' );
		unmount();
	} );

	it( 'explains flows when there are none, and creates one', async () => {
		const client = fakeClient( {
			'GET flows': { items: [], total: 0, total_pages: 1 },
			'POST flows': flowSummary( {
				id: 9,
				name: 'New flow',
				has_draft: false,
			} ),
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		expect( container.textContent ).toContain( 'No flows yet' );
		await click( button( container, 'Add your first flow' ) );
		const input = document.querySelector(
			'.components-modal__content input'
		);
		expect( input ).not.toBeNull();
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			)?.set?.call( input, 'New flow' );
			input?.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await click( button( document.body, 'Create' ) );

		expect( client.sent[ 1 ] ).toEqual( {
			method: 'POST',
			path: 'flows',
			body: { name: 'New flow' },
			query: undefined,
		} );
		expect( window.location.search ).toBe( '?view=flow&flow=9' );
		unmount();
	} );
} );
