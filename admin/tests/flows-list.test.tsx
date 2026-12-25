import { parseFlowSummary } from '../src/api/flows';
import {
	FlowsList,
	activityLabel,
	lastDeliveryDetail,
	normalizeView,
	publishState,
	queryOf,
	rangeText,
	statusLabel,
	visibleTabs,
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

	it( 'asks the server for the page, search, tab, filters and order the view shows', () => {
		expect(
			queryOf(
				{
					type: 'table',
					page: 2,
					perPage: 20,
					search: 'order',
					sort: { field: 'name', direction: 'asc' },
					filters: [
						{
							field: 'route',
							operator: 'is',
							value: 'wp.post.published',
						},
					],
				},
				'failing'
			)
		).toEqual( {
			page: 2,
			perPage: 20,
			search: 'order',
			orderby: 'name',
			view: 'failing',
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
		expect( statusLabel( draft ) ).toBe( 'Disabled' );
		expect( publishState( draft ) ).toBe( 'never' );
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
		expect( publishState( live ) ).toBe( 'edits' );
		expect( publishState( { ...live, hasDraft: false } ) ).toBeNull();
		expect( activityLabel( live ) ).toBe( '5 deliveries, 1 not delivered' );
		expect(
			activityLabel(
				parseFlowSummary( flowSummary( { deliveries: null } ) )
			)
		).toBe( 'Unknown' );
	} );

	it( 'calls a flow failing only while it is on and its last live delivery did not get through', () => {
		const revision = {
			id: 1,
			revision_no: 1,
			trigger_id: 'wp.post.published',
		};
		const last = ( status: string, httpStatus: number | null ) => ( {
			recent_days: 7,
			counts: { [ status ]: 1 },
			last_at: '2026-12-19T10:00:00Z',
			last: {
				status,
				http_status: httpStatus,
				at: '2026-12-19T10:00:00Z',
			},
		} );

		const failing = parseFlowSummary(
			flowSummary( {
				enabled: true,
				active_revision: revision,
				deliveries: last( 'failed', 502 ),
			} )
		);
		expect( statusLabel( failing ) ).toBe( 'Failing' );
		expect( lastDeliveryDetail( failing ) ).toBe( 'HTTP 502, bad gateway' );

		const off = parseFlowSummary(
			flowSummary( {
				active_revision: revision,
				deliveries: last( 'failed', null ),
			} )
		);
		expect( statusLabel( off ) ).toBe( 'Disabled' );
		expect( lastDeliveryDetail( off ) ).toBe( 'Failed' );

		const retrying = parseFlowSummary(
			flowSummary( {
				enabled: true,
				active_revision: revision,
				deliveries: last( 'retry_wait', 503 ),
			} )
		);
		expect( statusLabel( retrying ) ).toBe( 'Enabled' );
		expect( lastDeliveryDetail( parseFlowSummary( flowSummary() ) ) ).toBe(
			''
		);
	} );

	it( 'shows a tab only while it holds a flow, and always the current one', () => {
		const counts = {
			all: 4,
			enabled: 3,
			disabled: 1,
			failing: 0,
			unpublished: 2,
		};
		expect( visibleTabs( counts, 'all' ) ).toEqual( [
			'all',
			'enabled',
			'disabled',
			'unpublished',
		] );
		expect( visibleTabs( counts, 'failing' ) ).toContain( 'failing' );
		expect( visibleTabs( null, 'all' ) ).toEqual( [ 'all' ] );
	} );

	it( 'says which flows a page shows', () => {
		expect( rangeText( 2, 20, 48 ) ).toBe( 'Showing 21–40 of 48 flows' );
		expect( rangeText( 3, 20, 48 ) ).toBe( 'Showing 41–48 of 48 flows' );
		expect( rangeText( 1, 20, 1 ) ).toBe( 'Showing 1–1 of 1 flow' );
		expect( rangeText( 1, 20, 0 ) ).toBe( 'No flows match.' );
	} );

	it( 'summarises the flows and opens a tab from a card', async () => {
		const views = {
			all: 3,
			enabled: 2,
			disabled: 1,
			failing: 1,
			unpublished: 0,
		};
		const client = fakeClient( {
			'GET flows': { items: [ flowSummary() ], total: 1, views },
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		expect( container.textContent ).toContain(
			'failing: last delivery not delivered'
		);
		expect( container.textContent ).not.toContain(
			'with unpublished edits'
		);
		expect( container.textContent ).not.toContain(
			'All flows delivering normally'
		);
		const tabs = Array.from(
			container.querySelectorAll( '.webhook-craft-view-tab' )
		).map( ( tab ) => tab.textContent );
		expect( tabs ).toEqual( [
			'All (3)',
			'Enabled (2)',
			'Disabled (1)',
			'Failing (1)',
		] );

		const card = container.querySelector(
			'.webhook-craft-stat.is-failing'
		);
		await click( card );
		expect( client.sent[ client.sent.length - 1 ]?.query ).toMatchObject( {
			view: 'failing',
			page: 1,
		} );
		unmount();
	} );

	it( 'says all is well when nothing is failing or waiting to be published', async () => {
		const client = fakeClient( {
			'GET flows': {
				items: [ flowSummary( { has_draft: false } ) ],
				total: 1,
				views: {
					all: 1,
					enabled: 1,
					disabled: 0,
					failing: 0,
					unpublished: 0,
				},
			},
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		expect( container.textContent ).toContain(
			'All flows delivering normally'
		);
		unmount();
	} );

	it( 'publishes saved edits from the list after saying what goes live', async () => {
		const edited = flowSummary( {
			enabled: true,
			active_revision: {
				id: 1,
				revision_no: 1,
				trigger_id: 'wp.post.published',
			},
		} );
		const client = fakeClient( {
			'GET flows': { items: [ edited ], total: 1 },
			'GET flows/7': {
				...edited,
				definition: '{}',
				definition_source: 'draft',
				issues: [],
			},
			'POST flows/7/publish': { ...edited, has_draft: false },
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		expect( container.textContent ).toContain( 'Unpublished edits' );
		await click( button( container, 'Publish' ) );
		await flush();
		expect( document.body.textContent ).toContain(
			'The flow is on, so the next event is sent with these edits.'
		);
		await click(
			button(
				document.querySelector(
					'.components-modal__content'
				) as HTMLElement,
				'Publish'
			)
		);
		await flush();

		expect(
			client.sent.find( ( entry ) => entry.method === 'POST' )
		).toEqual( {
			method: 'POST',
			path: 'flows/7/publish',
			body: { lock_version: 3 },
			query: undefined,
		} );
		expect( container.textContent ).toContain( 'Published "Order sync".' );
		unmount();
	} );

	it( 'does not offer to publish edits that have problems', async () => {
		const edited = flowSummary( {
			active_revision: {
				id: 1,
				revision_no: 1,
				trigger_id: 'wp.post.published',
			},
		} );
		const client = fakeClient( {
			'GET flows': { items: [ edited ], total: 1 },
			'GET flows/7': {
				...edited,
				definition: '{}',
				definition_source: 'draft',
				issues: [ { code: 'webhook_craft_required', pointer: '/x' } ],
			},
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();
		await click( button( container, 'Publish' ) );
		await flush();

		const modal = document.querySelector(
			'.components-modal__content'
		) as HTMLElement;
		expect( modal.textContent ).toContain(
			'The saved edits have 1 problem to fix before they can be published.'
		);
		expect( button( modal, 'Publish' ) ).toBeNull();
		unmount();
	} );

	it( 'turns a published flow on from its switch; an unpublished one cannot be', async () => {
		const published = flowSummary( {
			active_revision: {
				id: 1,
				revision_no: 1,
				trigger_id: 'wp.post.published',
			},
			has_draft: false,
		} );
		const client = fakeClient( {
			'GET flows': {
				items: [ published, flowSummary( { id: 8, name: 'New' } ) ],
				total: 2,
			},
			'POST flows/7/enable': { ...published, enabled: true },
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		const switches = Array.from(
			container.querySelectorAll< HTMLButtonElement >(
				'button[role="switch"]'
			)
		);
		expect( switches.map( ( each ) => each.disabled ) ).toEqual( [
			false,
			true,
		] );
		await click( switches[ 0 ] ?? null );
		await flush();

		expect(
			client.sent.find( ( entry ) => entry.method === 'POST' )
		).toMatchObject( {
			path: 'flows/7/enable',
			body: { lock_version: 3 },
		} );
		expect( container.textContent ).toContain(
			'"Order sync" is on and sends its published version.'
		);
		unmount();
	} );

	it( 'counts deliveries in any state without calling them sent, and says when history is unknown', async () => {
		const revision = {
			id: 1,
			revision_no: 1,
			trigger_id: 'wp.post.published',
		};
		const client = fakeClient( {
			'GET flows': {
				items: [
					flowSummary( {
						active_revision: revision,
						deliveries: {
							recent_days: 7,
							counts: {
								queued: 1,
								cancelled: 1,
								preparation_failed: 1,
							},
							last_at: '2026-12-19T10:00:00Z',
							last: {
								status: 'queued',
								http_status: null,
								at: '2026-12-19T10:00:00Z',
							},
						},
					} ),
					flowSummary( {
						id: 8,
						name: 'Unread history',
						active_revision: revision,
						deliveries: null,
					} ),
					flowSummary( {
						id: 9,
						name: 'Quiet',
						active_revision: revision,
					} ),
				],
				total: 3,
			},
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		const rows = Array.from( container.querySelectorAll( 'tbody tr' ) );
		const row = ( name: string ) =>
			rows.find( ( each ) => each.textContent?.includes( name ) )
				?.textContent ?? '';

		expect( row( 'Order sync' ) ).toContain( '3 deliveries' );
		expect( row( 'Order sync' ) ).toContain( '1 not delivered' );
		expect( row( 'Order sync' ) ).toContain( 'Queued' );
		expect( row( 'Order sync' ) ).not.toContain( 'sent' );
		expect( row( 'Unread history' ) ).toContain( 'Unknown' );
		expect( row( 'Unread history' ) ).not.toContain( 'Nothing sent yet' );
		expect( row( 'Quiet' ) ).toContain( 'Nothing sent yet' );
		unmount();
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

	it( 'explains flows when there are none, and starts the wizard or an example', async () => {
		const client = fakeClient( {
			'GET flows': { items: [], total: 0, total_pages: 1 },
		} );
		const { container, unmount } = await render(
			<FlowsList
				client={ client }
				triggers={ [
					...triggers,
					{
						id: 'wc.order.paid',
						label: 'Order paid',
						description: '',
						source: 'woocommerce',
						optionsSchema: {},
						providers: [],
					},
				] }
			/>
		);
		await flush();

		expect( container.textContent ).toContain( 'No flows yet' );
		// Only examples whose trigger the site offers: no user trigger here.
		const examples = Array.from(
			container.querySelectorAll( '.webhook-craft-starter strong' ),
			( title ) => title.textContent
		);
		expect( examples ).toEqual( [ 'Send paid orders', 'Send new posts' ] );

		await click( button( container, 'Add your first flow' ) );
		expect( window.location.search ).toBe( '?view=new' );

		await click(
			container.querySelector( '.webhook-craft-starter' ) as Element
		);
		expect( window.location.search ).toBe(
			'?view=new&trigger=wc.order.paid'
		);
		// Nothing is created from the list: the wizard creates the flow.
		expect( client.sent.map( ( entry ) => entry.method ) ).toEqual( [
			'GET',
		] );
		unmount();
	} );
} );
