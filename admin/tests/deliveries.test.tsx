import { ApiError } from '../src/api/client';
import {
	Deliveries,
	deliveryQueryOf,
	initialView,
} from '../src/screens/Deliveries';
import { DeliveryDetail } from '../src/screens/DeliveryDetail';
import {
	button,
	click,
	fakeClient,
	field,
	flowSummary,
	flush,
	render,
} from './support';

function summary( overrides: Record< string, unknown > = {} ) {
	return {
		id: 41,
		uuid: 'd-41',
		flow_id: 7,
		trigger_id: 'wp.post.published',
		source: { type: 'post', id: 12 },
		status: 'delivered',
		is_test: false,
		attempt_count: 1,
		max_attempts: 5,
		last_http_status: 200,
		last_error_code: null,
		parent_id: null,
		replay_mode: null,
		created_at: '2026-12-19T10:00:00Z',
		next_attempt_at: null,
		terminal_at: '2026-12-19T10:00:01Z',
		...overrides,
	};
}

function detail( overrides: Record< string, unknown > = {} ) {
	return {
		...summary(),
		revision_id: 3,
		event_uuid: 'e-1',
		has_request: true,
		request: {
			method: 'POST',
			url_masked: 'https://hooks.example.com/…',
			header_names: [ 'Content-Type', 'Idempotency-Key' ],
			content_type: 'application/json',
			body_bytes: 120,
			authentication: 'bearer',
			timeout: 15,
			idempotency_header: true,
		},
		attempts: [
			{
				attempt_no: 1,
				started_at: '2026-12-19T10:00:00Z',
				finished_at: '2026-12-19T10:00:01Z',
				outcome: 'delivered',
				http_status: 200,
				duration_ms: 230,
				error_code: null,
			},
		],
		replay: { blocker: null, default_mode: 'preserve', count: 0 },
		...overrides,
	};
}

describe( 'delivery history', () => {
	it( 'maps the view to the server query: state, live or test, and flow', () => {
		expect(
			deliveryQueryOf( {
				...initialView( 7 ),
				filters: [
					{ field: 'status', operator: 'is', value: 'retry_wait' },
					{ field: 'kind', operator: 'is', value: 'test' },
					{ field: 'flow', operator: 'is', value: '7' },
				],
			} )
		).toEqual( {
			page: 1,
			perPage: 20,
			status: 'retry_wait',
			kind: 'test',
			flowId: 7,
		} );
		// Values the server does not know are not sent.
		expect(
			deliveryQueryOf( {
				...initialView(),
				filters: [
					{ field: 'status', operator: 'is', value: 'nonsense' },
					{ field: 'flow', operator: 'is', value: '0' },
				],
			} )
		).toEqual( { page: 1, perPage: 20 } );
	} );

	it( 'lists deliveries with states in words and flow names, starting from the flow in the address', async () => {
		const client = fakeClient( {
			'GET deliveries': {
				items: [
					summary(),
					summary( {
						id: 42,
						status: 'unknown',
						last_http_status: null,
						last_error_code: 'webhook_craft_timeout',
						parent_id: 41,
					} ),
				],
				total: 2,
				total_pages: 1,
			},
			'GET flows': {
				items: [ flowSummary() ],
				total: 1,
				total_pages: 1,
			},
		} );
		const { container, unmount } = await render(
			<Deliveries client={ client } canReadFlows flow={ 7 } />
		);
		await flush();

		const history = client.sent.find(
			( sent ) => sent.path === 'deliveries'
		);
		expect( history?.query ).toMatchObject( { flow_id: 7, page: 1 } );
		const text = container.textContent ?? '';
		expect( text ).toContain( 'Accepted by the destination' );
		expect( text ).toContain( 'Uncertain (may have arrived)' );
		expect( text ).toContain( 'Replay of #41' );
		expect( text ).toContain( 'webhook_craft_timeout' );
		expect( text ).toContain( 'Order sync' );
		unmount();
	} );

	it( 'explains an empty history', async () => {
		const client = fakeClient( {
			'GET deliveries': { items: [], total: 0, total_pages: 1 },
		} );
		const { container, unmount } = await render(
			<Deliveries client={ client } canReadFlows={ false } />
		);
		await flush();

		expect( container.textContent ).toContain( 'No deliveries yet.' );
		expect( client.sent.some( ( sent ) => sent.path === 'flows' ) ).toBe(
			false
		);
		unmount();
	} );
} );

describe( 'delivery detail', () => {
	it( 'shows the masked request and each attempt, never a body', async () => {
		const client = fakeClient( { 'GET deliveries/41': detail() } );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();

		const text = container.textContent ?? '';
		expect( text ).toContain( 'POST https://hooks.example.com/…' );
		expect( text ).toContain( 'Content-Type, Idempotency-Key' );
		expect( text ).toContain( 'application/json, 120 bytes (not shown)' );
		expect( text ).toContain( 'Attempt 1: Accepted · HTTP 200' );
		expect( text ).toContain( '230 ms' );
		expect( text ).toContain(
			'It does not prove the receiver processed the data.'
		);
		// A finished delivery cannot be cancelled.
		expect( button( container, 'Cancel delivery' ) ).toBeNull();
		unmount();
	} );

	it( 'offers no reveal without the sensitive-data capability', async () => {
		const client = fakeClient( { 'GET deliveries/41': detail() } );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();
		expect( button( container, 'Reveal request…' ) ).toBeNull();
		unmount();
	} );

	it( 'reveals the request only after confirmation, and hides it again', async () => {
		const client = fakeClient( {
			'GET deliveries/41': detail(),
			'POST deliveries/41/reveal': {
				id: 41,
				method: 'POST',
				url: 'https://hooks.example.com/in/abc',
				headers: [ { name: 'X-Shop', value: 'demo' } ],
				content_type: 'application/json',
				body: '{"order":1}',
				body_bytes: 11,
				authentication: 'bearer',
			},
		} );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
				canReveal
			/>
		);
		await flush();

		await click( button( container, 'Reveal request…' ) );
		await click( button( document.body, 'Cancel' ) );
		expect( client.sent.some( ( sent ) => sent.method === 'POST' ) ).toBe(
			false
		);

		await click( button( container, 'Reveal request…' ) );
		const dialog = document.querySelector( '.components-modal__frame' );
		expect( dialog?.textContent ).toContain(
			'Your user name and the time are recorded'
		);
		await click( button( dialog as HTMLElement, 'Reveal request' ) );
		const posted = client.sent.find( ( sent ) => sent.method === 'POST' );
		expect( posted?.path ).toBe( 'deliveries/41/reveal' );
		expect( posted?.body ).toEqual( { confirm: true } );

		const text = container.textContent ?? '';
		expect( text ).toContain( 'POST https://hooks.example.com/in/abc' );
		expect( text ).toContain( 'X-Shop: demo' );
		expect( text ).toContain( '{"order":1}' );
		expect( text ).toContain( 'bearer (added when sending; never shown)' );

		await click( button( container, 'Hide request' ) );
		expect( container.textContent ).not.toContain( '{"order":1}' );
		unmount();
	} );

	it( 'cancels a waiting delivery only after confirmation', async () => {
		const client = fakeClient( {
			'GET deliveries/41': detail( {
				status: 'retry_wait',
				next_attempt_at: '2026-12-19T10:05:00Z',
				terminal_at: null,
				replay: {
					blocker: 'webhook_craft_delivery_not_replayable',
					default_mode: null,
					count: 0,
				},
			} ),
			'POST deliveries/41/cancel': {
				id: 41,
				status: 'cancelled',
			},
		} );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();
		expect( container.textContent ).toContain( 'Next attempt' );
		expect( button( container, 'Replay…' ) ).toBeNull();

		await click( button( container, 'Cancel delivery' ) );
		expect( client.sent.some( ( sent ) => sent.method === 'POST' ) ).toBe(
			false
		);
		await click( button( document.body, 'Keep it' ) );
		expect( client.sent.some( ( sent ) => sent.method === 'POST' ) ).toBe(
			false
		);

		await click( button( container, 'Cancel delivery' ) );
		const dialog = document.querySelector( '.components-modal__frame' );
		await click( button( dialog as HTMLElement, 'Cancel delivery' ) );
		const posted = client.sent.find( ( sent ) => sent.method === 'POST' );
		expect( posted?.path ).toBe( 'deliveries/41/cancel' );
		expect( posted?.body ).toEqual( { confirm: true } );
		expect( container.textContent ).toContain( 'Delivery cancelled.' );
		unmount();
	} );

	it( 'replays only after the duplicate risk is accepted, naming the replay count seen', async () => {
		const client = fakeClient( {
			'GET deliveries/41': detail( {
				replay: { blocker: null, default_mode: 'preserve', count: 2 },
			} ),
			'POST deliveries/41/replay': {
				id: 50,
				status: 'queued',
				is_test: false,
				parent_id: 41,
			},
		} );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();
		await click( button( container, 'Replay…' ) );

		expect( document.body.textContent ).toContain(
			'It was already replayed 2 times.'
		);
		const queue = button( document.body, 'Queue replay' );
		expect( queue?.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		await click( queue );
		expect( client.sent.some( ( sent ) => sent.method === 'POST' ) ).toBe(
			false
		);

		await click(
			field(
				document.body,
				'Use a new key, so the receiver treats it as a new delivery'
			)
		);
		await click(
			field(
				document.body,
				'I understand the receiver may get this data twice.'
			)
		);
		await click( button( document.body, 'Queue replay' ) );

		const posted = client.sent.find( ( sent ) => sent.method === 'POST' );
		expect( posted?.path ).toBe( 'deliveries/41/replay' );
		expect( posted?.body ).toEqual( {
			confirm: true,
			mode: 'new',
			expected_replays: 2,
		} );
		expect( container.textContent ).toContain( 'Replay queued.' );
		expect( button( container, 'Open delivery #50' ) ).not.toBeNull();
		unmount();
	} );

	it( 'replays with a new key when the request had no idempotency header', async () => {
		const plain = detail();
		const client = fakeClient( {
			'GET deliveries/41': {
				...plain,
				request: { ...plain.request, idempotency_header: false },
				replay: { blocker: null, default_mode: 'new', count: 0 },
			},
			'POST deliveries/41/replay': { id: 51, status: 'queued' },
		} );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();
		await click( button( container, 'Replay…' ) );

		expect( document.body.textContent ).not.toContain( 'Idempotency key' );
		await click(
			field(
				document.body,
				'I understand the receiver may get this data twice.'
			)
		);
		await click( button( document.body, 'Queue replay' ) );
		expect(
			client.sent.find( ( sent ) => sent.method === 'POST' )?.body
		).toEqual( { confirm: true, mode: 'new', expected_replays: 0 } );
		unmount();
	} );

	it( 'reports a replay written meanwhile and reads the delivery again', async () => {
		let reads = 0;
		const client = fakeClient( {
			'GET deliveries/41': () => {
				reads++;
				return detail();
			},
			'POST deliveries/41/replay': new ApiError(
				'webhook_craft_replay_conflict',
				409
			),
		} );
		const { container, unmount } = await render(
			<DeliveryDetail
				client={ client }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();
		await click( button( container, 'Replay…' ) );
		await click(
			field(
				document.body,
				'I understand the receiver may get this data twice.'
			)
		);
		await click( button( document.body, 'Queue replay' ) );

		expect( container.textContent ).toContain(
			'This delivery was replayed since you opened it.'
		);
		expect( reads ).toBe( 2 );
		unmount();
	} );

	it( 'says why a replay is not offered, and offers no action without the replay capability', async () => {
		const blocked = fakeClient( {
			'GET deliveries/41': detail( {
				replay: {
					blocker: 'webhook_craft_flow_disabled',
					default_mode: null,
					count: 0,
				},
			} ),
		} );
		const first = await render(
			<DeliveryDetail
				client={ blocked }
				id={ 41 }
				canReplay
				canReadFlows
			/>
		);
		await flush();
		expect( first.container.textContent ).toContain(
			'The flow is disabled or deleted.'
		);
		expect( button( first.container, 'Replay…' ) ).toBeNull();
		first.unmount();

		const viewer = fakeClient( { 'GET deliveries/41': detail() } );
		const second = await render(
			<DeliveryDetail
				client={ viewer }
				id={ 41 }
				canReplay={ false }
				canReadFlows={ false }
			/>
		);
		await flush();
		expect( button( second.container, 'Replay…' ) ).toBeNull();
		expect( second.container.textContent ).toContain( 'Flow #7' );
		expect( button( second.container, 'Flow #7' ) ).toBeNull();
		second.unmount();
	} );
} );
