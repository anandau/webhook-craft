import { ApiError } from '../src/api/client';
import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { issuesByTab, starterDefinition, tabOf } from '../src/editor/model';
import { stringifyJson } from '../src/json/strict';
import { FlowEditor } from '../src/screens/FlowEditor';
import {
	button,
	catalog as rawCatalog,
	click,
	fakeClient,
	field,
	flowSummary,
	flush,
	render,
	type,
} from './support';

const capabilities = {
	manageFlows: true,
	manageCredentials: false,
	viewLogs: true,
	sendTests: true,
	replay: true,
	manageSettings: true,
	viewSensitive: false,
};

// Compact, as the server stores it, with a payload literal whose keys look like numbers.
const DEFINITION =
	'{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"conditions":null,' +
	'"payload":{"kind":"literal","value":{"b":1,"10":"x","2":{}}},' +
	'"destination":{"url":"https://hooks.example.com/in","method":"POST","body_format":"json","headers":[],"query":[],"authentication":{"type":"none"},"timeout_seconds":15},' +
	'"delivery":{"max_attempts":5,"retry_mode":"safe_only","missing_value_policy":"error"}}';

async function catalogFixture(): Promise< Catalog > {
	return getCatalog( fakeClient( { 'GET catalog': rawCatalog } ) );
}

function detail( overrides: Record< string, unknown > = {} ) {
	return {
		...flowSummary(),
		definition: DEFINITION,
		definition_source: 'draft',
		issues: [],
		...overrides,
	};
}

describe( 'editor model', () => {
	it( 'groups issues by tab', () => {
		expect( tabOf( '/destination/url' ) ).toBe( 'destination' );
		expect( tabOf( '/schema_version' ) ).toBeNull();
		expect( tabOf( '' ) ).toBeNull();
		const grouped = issuesByTab( [
			{ code: 'a', pointer: '/payload/entries/0' },
			{ code: 'b', pointer: '' },
		] );
		expect( grouped.payload ).toHaveLength( 1 );
		expect( grouped.general ).toHaveLength( 1 );
	} );

	it( 'starts a new flow with the catalog defaults', async () => {
		const text = stringifyJson(
			starterDefinition( await catalogFixture() )
		);
		expect( text ).toBe(
			'{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"conditions":null,' +
				'"payload":{"kind":"object","entries":[]},' +
				'"destination":{"url":"","method":"POST","body_format":"json","headers":[],"query":[],"authentication":{"type":"none"},"timeout_seconds":15},' +
				'"delivery":{"max_attempts":5,"retry_mode":"safe_only","missing_value_policy":"error"}}'
		);
	} );
} );

describe( 'flow editor', () => {
	it( 'saves exactly what was read, with only the edited member changed', async () => {
		const client = fakeClient( {
			'GET flows/7': detail(),
			'PATCH flows/7': {
				...flowSummary( { lock_version: 4 } ),
				issues: [],
			},
		} );
		const { container, unmount } = await render(
			<FlowEditor
				client={ client }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		expect( button( container, 'Save draft' )?.disabled ).toBe( true );
		await click( button( container, 'Destination' ) );
		await type(
			field( container, 'Send to (HTTPS address)' ),
			'https://hooks.example.com/v2'
		);
		expect( container.textContent ).toContain( 'Unsaved changes' );
		expect( button( container, 'Publish' )?.disabled ).toBe( true );

		await click( button( container, 'Save draft' ) );
		const patch = client.sent.find( ( sent ) => sent.method === 'PATCH' );
		expect( patch?.body ).toEqual( {
			lock_version: 3,
			definition: DEFINITION.replace(
				'https://hooks.example.com/in',
				'https://hooks.example.com/v2'
			),
		} );
		expect( container.textContent ).toContain( 'Draft saved.' );
		expect( container.textContent ).not.toContain( 'Unsaved changes' );
		expect( button( container, 'Publish' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'keeps JSON text that is not accepted out of the draft and blocks saving', async () => {
		const client = fakeClient( { 'GET flows/7': detail() } );
		const { container, unmount } = await render(
			<FlowEditor
				client={ client }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		await click( button( container, 'Payload' ) );
		const payload = container.querySelector( 'textarea' );
		await type( payload, '{"kind":"literal","value":12.50}' );
		expect( container.textContent ).toContain(
			'numbers must be whole numbers'
		);
		expect( container.textContent ).toContain(
			'Fix the JSON marked below before saving.'
		);
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );

		await type( payload, '{"kind":"literal","value":"12.50"}' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'shows the server’s issues on their tabs and a conflict as a reload hint', async () => {
		const client = fakeClient( {
			'GET flows/7': detail( {
				issues: [
					{
						code: 'webhook_craft_url_not_https',
						pointer: '/destination/url',
					},
				],
			} ),
			'PATCH flows/7': new ApiError( 'webhook_craft_flow_conflict', 409 ),
		} );
		const { container, unmount } = await render(
			<FlowEditor
				client={ client }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		expect( button( container, 'Destination (1)' ) ).not.toBeNull();
		expect( button( container, 'Publish' )?.disabled ).toBe( true );
		await click( button( container, 'Destination (1)' ) );
		expect( container.textContent ).toContain(
			'webhook_craft_url_not_https'
		);

		await type( field( container, 'Flow name' ), 'Renamed' );
		await click( button( container, 'Save draft' ) );
		expect( container.textContent ).toContain(
			'This flow was changed somewhere else'
		);
		expect( container.textContent ).toContain( 'Unsaved changes' );
		unmount();
	} );

	it( 'starts an unpublished flow without a definition from the starter', async () => {
		const client = fakeClient( {
			'GET flows/7': detail( {
				definition: null,
				definition_source: 'none',
				has_draft: false,
			} ),
			'PATCH flows/7': {
				...flowSummary( { lock_version: 4 } ),
				issues: [
					{
						code: 'webhook_craft_url_required',
						pointer: '/destination/url',
					},
				],
			},
		} );
		const { container, unmount } = await render(
			<FlowEditor
				client={ client }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		expect( button( container, 'Enable' )?.disabled ).toBe( true );
		await click( button( container, 'Save draft' ) );
		expect(
			String( client.sent[ client.sent.length - 1 ]?.body?.definition )
		).toContain( '"url":""' );
		expect( button( container, 'Destination (1)' ) ).not.toBeNull();
		unmount();
	} );
} );
