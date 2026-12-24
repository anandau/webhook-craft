/**
 * ARCHITECTURE.md §17.2 (stored XSS): text the server returns, such as a flow or credential
 * name an administrator saved, or an error code, is shown as text and never becomes markup.
 */
import { Credentials } from '../src/screens/Credentials';
import { Deliveries } from '../src/screens/Deliveries';
import { FlowsList } from '../src/screens/FlowsList';
import { fakeClient, flowSummary, flush, render } from './support';

const markup =
	'<img src=x onerror="window.__webhookCraftXss=1"><script>window.__webhookCraftXss=2</script>';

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

function page( items: unknown[] ) {
	return { items, total: items.length, total_pages: 1 };
}

function expectText( container: HTMLElement ) {
	expect( container.textContent ).toContain( markup );
	expect( container.querySelector( 'img, script, [onerror]' ) ).toBeNull();
	expect(
		( window as unknown as Record< string, unknown > ).__webhookCraftXss
	).toBeUndefined();
}

describe( 'stored markup is shown as text', () => {
	it( 'in the flow list: name and destination host', async () => {
		const client = fakeClient( {
			'GET flows': page( [
				flowSummary( {
					name: markup,
					destination_host: '<b>bold</b>.example.com',
				} ),
			] ),
		} );
		const { container, unmount } = await render(
			<FlowsList client={ client } triggers={ triggers } />
		);
		await flush();

		expectText( container );
		expect( container.querySelector( 'b' ) ).toBeNull();
		unmount();
	} );

	it( 'in the delivery history: flow name and error code', async () => {
		const client = fakeClient( {
			'GET deliveries': page( [
				{
					id: 41,
					uuid: 'd-41',
					flow_id: 7,
					trigger_id: 'wp.post.published',
					source: { type: 'post', id: 12 },
					status: 'failed',
					is_test: false,
					attempt_count: 1,
					max_attempts: 5,
					last_http_status: null,
					last_error_code: markup,
					parent_id: null,
					replay_mode: null,
					created_at: '2026-12-19T10:00:00Z',
					next_attempt_at: null,
					terminal_at: '2026-12-19T10:00:01Z',
				},
			] ),
			'GET flows': page( [ flowSummary( { name: markup } ) ] ),
		} );
		const { container, unmount } = await render(
			<Deliveries client={ client } canReadFlows />
		);
		await flush();

		expect(
			container.querySelector( 'img, script, [onerror]' )
		).toBeNull();
		expect( container.textContent ).toContain( markup );
		unmount();
	} );

	it( 'in the credentials list: name and header', async () => {
		const client = fakeClient( {
			'GET credentials': page( [
				{
					id: 3,
					uuid: 'c-3',
					name: markup,
					type: 'api_key_header',
					header: 'X-Key',
					active: true,
					created_at: '2026-12-19T10:00:00Z',
					updated_at: '2026-12-19T10:00:00Z',
					revoked_at: null,
					references: 1,
				},
			] ),
		} );
		const { container, unmount } = await render(
			<Credentials client={ client } />
		);
		await flush();

		expect( container.textContent ).toContain( 'API key in a header' );
		expectText( container );
		unmount();
	} );
} );
