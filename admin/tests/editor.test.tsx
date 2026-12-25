import { act } from 'react';

import { ApiError } from '../src/api/client';
import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { issuesByTab, starterDefinition, tabOf } from '../src/editor/model';
import { stringifyJson } from '../src/json/strict';
import { useRoute } from '../src/router';
import { FlowEditor } from '../src/screens/FlowEditor';
import {
	button,
	catalog as rawCatalog,
	click,
	deferred,
	fakeClient,
	field,
	flowSummary,
	flush,
	render,
	section,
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

	it( 'starts a new flow with no trigger chosen and the catalog defaults', async () => {
		const text = stringifyJson(
			starterDefinition( await catalogFixture() )
		);
		expect( text ).toBe(
			'{"schema_version":1,"trigger":{"id":"","options":{}},"conditions":null,' +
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
		await click( section( container, 'Destination' ) );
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

	it( 'blocks saving and publishing while a field holds text that is not accepted', async () => {
		// A saved draft with no issues, so Publish starts enabled.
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
		expect( button( container, 'Publish' )?.disabled ).toBe( false );

		await click( section( container, 'Payload' ) );
		await click( button( container, 'Edit as JSON' ) );
		const payload = container.querySelector( 'textarea' );
		await type( payload, '{"kind":"literal","value":12.50}' );
		expect( container.textContent ).toContain(
			'numbers must be whole numbers'
		);
		expect( container.textContent ).toContain(
			'Fix the fields marked with ! before saving or publishing.'
		);
		expect( container.textContent ).toContain( 'Unsaved changes' );
		expect( section( container, 'Payload !' ) ).not.toBeNull();
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );
		expect( button( container, 'Publish' )?.disabled ).toBe( true );

		// Back to the saved value: nothing to save, and Publish is allowed again.
		await type(
			payload,
			'{"kind":"literal","value":{"b":1,"10":"x","2":{}}}'
		);
		expect( container.textContent ).not.toContain( 'Unsaved changes' );
		expect( button( container, 'Publish' )?.disabled ).toBe( false );

		await type( payload, '{"kind":"literal","value":"12.50"}' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		expect( button( container, 'Publish' )?.disabled ).toBe( true );
		expect( client.sent.map( ( sent ) => sent.method ) ).toEqual( [
			'GET',
		] );
		unmount();
	} );

	it( 'saves null conditions, which send for every event', async () => {
		const withConditions = DEFINITION.replace(
			'"conditions":null',
			'"conditions":{"kind":"group","match":"all","rules":[]}'
		);
		const client = fakeClient( {
			'GET flows/7': detail( { definition: withConditions } ),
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

		await click( section( container, 'Conditions' ) );
		await click( button( container, 'Edit as JSON' ) );
		await type( container.querySelector( 'textarea' ), 'null' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		await click( button( container, 'Save draft' ) );

		const patch = client.sent.find( ( sent ) => sent.method === 'PATCH' );
		expect( patch?.body ).toEqual( {
			lock_version: 3,
			definition: DEFINITION,
		} );
		unmount();
	} );

	it( 'keeps text that is not accepted when switching tabs', async () => {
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

		await click( section( container, 'Payload' ) );
		await click( button( container, 'Edit as JSON' ) );
		await type( container.querySelector( 'textarea' ), '{"kind":' );
		await click( section( container, 'Destination' ) );
		await type( field( container, 'Timeout (seconds)' ), '1.5' );
		expect( container.textContent ).toContain( 'Enter a whole number.' );

		await click( section( container, 'Delivery' ) );
		await click( section( container, 'Payload !' ) );
		expect( container.querySelector( 'textarea' )?.value ).toBe(
			'{"kind":'
		);
		expect( container.textContent ).toContain( 'Invalid JSON' );

		await click( section( container, 'Destination !' ) );
		expect( field( container, 'Timeout (seconds)' )?.value ).toBe( '1.5' );
		expect( container.textContent ).toContain( 'Enter a whole number.' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );
		unmount();
	} );

	/**
	 * The flow editor on the Destination tab. With `rawQuery`, the query holds an entry the
	 * builder cannot show, so it is edited as JSON text.
	 *
	 * @param rawQuery Whether to start with an unreadable query.
	 */
	async function destination( rawQuery = false ) {
		const client = fakeClient( {
			'GET flows/7': detail(
				rawQuery
					? {
							definition: DEFINITION.replace(
								'"query":[]',
								'"query":[{"value":{"kind":"literal","value":"x"}}]'
							),
						}
					: {}
			),
		} );
		const rendered = await render(
			<FlowEditor
				client={ client }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();
		await click( section( rendered.container, 'Destination' ) );
		return rendered;
	}

	it( 'keeps saving blocked by an invalid query after the timeout is fixed', async () => {
		const { container, unmount } = await destination( true );
		await type( field( container, 'Query (JSON)' ), '{}' );
		expect( container.textContent ).toContain( 'The query must be a list' );
		await type( field( container, 'Timeout (seconds)' ), '20' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );

		await type( field( container, 'Query (JSON)' ), '[]' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'keeps saving blocked by an invalid timeout after the query is fixed', async () => {
		const { container, unmount } = await destination( true );
		await type( field( container, 'Timeout (seconds)' ), '1.5' );
		await type( field( container, 'Query (JSON)' ), '[ ]' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );

		await type( field( container, 'Timeout (seconds)' ), '20' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'edits query parameters with the builder', async () => {
		const { container, unmount } = await destination();
		expect( field( container, 'Query (JSON)' ) ).toBeNull();
		await click( button( container, 'Add query parameter' ) );
		await type( field( container, 'Query parameter 1: name' ), 'source' );
		expect( container.textContent ).toContain( 'Remove source' );
		await click( button( container, 'Remove source' ) );
		expect( container.textContent ).toContain( 'No query parameters.' );
		unmount();
	} );

	it( 'shows plain labels for the method, body format and authentication', async () => {
		const { container, unmount } = await destination();
		const options = Array.from(
			container.querySelectorAll( 'option' ),
			( option ) => option.textContent
		);
		expect( options ).toEqual(
			expect.arrayContaining( [ 'JSON', 'Form (URL-encoded)', 'None' ] )
		);
		expect( options ).not.toContain( 'json' );
		unmount();
	} );

	it( 'refuses -0 in a number field and keeps the other edits', async () => {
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

		await type( field( container, 'Flow name' ), 'Renamed' );
		await click( button( container, 'Preview' ) );
		await click( section( container, 'Destination' ) );
		for ( const text of [ '-0', '-00' ] ) {
			await type( field( container, 'Timeout (seconds)' ), text );
			expect( field( container, 'Timeout (seconds)' )?.value ).toBe(
				text
			);
			expect( container.textContent ).toContain(
				'Enter a whole number.'
			);
		}
		expect( field( container, 'Flow name' )?.value ).toBe( 'Renamed' );
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );
		expect( button( container, 'Publish' )?.disabled ).toBe( true );
		expect( button( container, 'Run preview' )?.disabled ).toBe( true );

		await type( field( container, 'Timeout (seconds)' ), '0' );
		expect( container.textContent ).not.toContain(
			'Enter a whole number.'
		);
		expect( button( container, 'Save draft' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'refuses -0 in an integer trigger option', async () => {
		const withLimit = {
			...rawCatalog,
			triggers: [
				{
					...rawCatalog.triggers[ 0 ],
					options_schema: {
						type: 'object',
						properties: { limit: { type: 'integer' } },
					},
				},
			],
		};
		const loaded = await getCatalog(
			fakeClient( { 'GET catalog': withLimit } )
		);
		const client = fakeClient( { 'GET flows/7': detail() } );
		const { container, unmount } = await render(
			<FlowEditor
				client={ client }
				catalog={ loaded }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		await type( field( container, 'limit' ), '-0' );
		expect( container.textContent ).toContain( 'Enter a whole number.' );
		expect( section( container, 'Trigger !' ) ).not.toBeNull();
		expect( button( container, 'Publish' )?.disabled ).toBe( true );

		await type( field( container, 'limit' ), '' );
		expect( section( container, 'Trigger' ) ).not.toBeNull();
		expect( button( container, 'Publish' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'confirms a test after publishing with the destination now published', async () => {
		const revision = ( id: number ) => ( {
			id,
			revision_no: id,
			trigger_id: 'wp.post.published',
		} );
		let current: unknown = detail( {
			active_revision: revision( 1 ),
			destination_host: 'hooks.example.com',
		} );
		const client = fakeClient( {
			'GET flows/7': () => current,
			'GET samples': {
				items: [
					{
						kind: 'synthetic',
						id: 'synthetic.post.basic',
						label: 'Sample post',
					},
				],
			},
			// The live revision, for "Review edits": the draft raises the attempts from 3 to 5.
			'GET flows/7/revisions/1': {
				...revision( 1 ),
				active: true,
				definition: DEFINITION.replace(
					'"max_attempts":5',
					'"max_attempts":3'
				),
			},
			// Like the server, an action answers with the summary only: no destination host.
			'POST flows/7/publish': () => {
				current = detail( {
					active_revision: revision( 2 ),
					destination_host: 'new.example.net',
					lock_version: 2,
				} );
				return flowSummary( {
					active_revision: revision( 2 ),
					lock_version: 2,
				} );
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

		// A published flow's changes are reviewed before they go live.
		await click( button( container, 'Publish changes' ) );
		await flush();
		const review = document.querySelector(
			'.webhook-craft-version-modal'
		) as HTMLElement;
		expect( review.textContent ).toContain( 'Attempts: 3 → 5' );
		expect( review.textContent ).toContain(
			'This flow is not sending. Publishing does not turn it on.'
		);
		await click( button( review, 'Publish changes' ) );
		await flush();
		await click( button( container, 'Preview' ) );
		await flush();
		await click( button( container, 'Send test…' ) );
		expect( document.body.textContent ).toContain(
			'This sends a real request to new.example.net, built by published revision 2'
		);
		expect(
			button( document.body, 'Send test' )?.getAttribute(
				'aria-disabled'
			)
		).not.toBe( 'true' );
		await click( button( document.body, 'Cancel' ) );
		unmount();
	} );

	it( 'drops a preview once a field holds an edit, accepted or not, and ignores a late answer', async () => {
		const answer = {
			valid: true,
			matched: false,
			payload_json: null,
			request: null,
			redacted: false,
			trace: [
				{
					pointer: '/conditions',
					step: 'conditions.evaluated',
					attributes: { matched: false },
				},
			],
			trace_truncated: false,
			warnings: [],
			errors: [],
		};
		let held = deferred< unknown >();
		const client = fakeClient( {
			'GET flows/7': detail(),
			'GET samples': {
				items: [
					{
						kind: 'synthetic',
						id: 'synthetic.post.basic',
						label: 'Sample post',
					},
				],
			},
			'POST preview': () => held.promise,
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
		await click( button( container, 'Preview' ) );
		await flush();
		await click( section( container, 'Destination' ) );

		await click( button( container, 'Run preview' ) );
		held.resolve( answer );
		await flush();
		expect( container.textContent ).toContain( 'Evaluation steps (1)' );

		// Text that is not accepted changes nothing in the definition, yet the result goes.
		await type( field( container, 'Timeout (seconds)' ), '-0' );
		expect( container.textContent ).not.toContain( 'Evaluation steps' );

		// An answer to a preview started before an edit is not shown after it.
		await type( field( container, 'Timeout (seconds)' ), '20' );
		held = deferred< unknown >();
		await click( button( container, 'Run preview' ) );
		await type( field( container, 'Timeout (seconds)' ), '-1.5' );
		held.resolve( answer );
		await flush();
		expect( container.textContent ).not.toContain( 'Evaluation steps' );
		unmount();
	} );

	it( 'keeps a typed name across enable and across a pending save', async () => {
		const published = {
			active_revision: {
				id: 1,
				revision_no: 1,
				trigger_id: 'wp.post.published',
			},
		};
		const held = deferred< unknown >();
		const client = fakeClient( {
			'GET flows/7': detail( published ),
			'POST flows/7/enable': flowSummary( {
				...published,
				enabled: true,
				lock_version: 4,
			} ),
			'PATCH flows/7': () => held.promise,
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

		await type( field( container, 'Flow name' ), 'Renamed' );
		await click( button( container, 'Sending' ) );
		expect( container.textContent ).toContain( 'Enabled. The flow sends' );
		expect( field( container, 'Flow name' )?.value ).toBe( 'Renamed' );
		expect( container.textContent ).toContain( 'Unsaved changes' );

		await click( button( container, 'Save draft' ) );
		expect( client.sent[ client.sent.length - 1 ]?.body ).toEqual( {
			lock_version: 4,
			name: 'Renamed',
		} );
		await type( field( container, 'Flow name' ), 'Renamed again' );
		held.resolve( {
			...flowSummary( {
				...published,
				name: 'Renamed',
				enabled: true,
				lock_version: 5,
			} ),
			issues: [],
		} );
		await flush();

		expect( field( container, 'Flow name' )?.value ).toBe(
			'Renamed again'
		);
		expect( container.textContent ).toContain( 'Unsaved changes' );
		await type( field( container, 'Flow name' ), 'Renamed' );
		expect( container.textContent ).not.toContain( 'Unsaved changes' );
		unmount();
	} );

	it( 'asks before leaving with unsaved changes, by link or by the back button', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=webhook-craft&view=flow&flow=7'
		);
		const loaded = await catalogFixture();
		const client = fakeClient( { 'GET flows/7': detail() } );
		function Shell() {
			const route = useRoute();
			return route.view === 'flow' ? (
				<FlowEditor
					client={ client }
					catalog={ loaded }
					capabilities={ capabilities }
					id={ route.id }
				/>
			) : (
				<p>{ 'Flows list' }</p>
			);
		}
		const { container, unmount } = await render( <Shell /> );
		await flush();

		await click( section( container, 'Payload' ) );
		await click( button( container, 'Edit as JSON' ) );
		await type( container.querySelector( 'textarea' ), '{"kind":' );

		// A link inside the app.
		await click( button( container, '← All flows' ) );
		expect( document.body.textContent ).toContain(
			'Leave with unsaved changes?'
		);
		expect( window.location.search ).toBe(
			'?page=webhook-craft&view=flow&flow=7'
		);
		await click( button( document.body, 'Stay' ) );
		expect( document.body.textContent ).not.toContain(
			'Leave with unsaved changes?'
		);
		expect( container.querySelector( 'textarea' )?.value ).toBe(
			'{"kind":'
		);

		// The browser's back button: the address is put back while the user decides.
		window.history.pushState( null, '', '?page=webhook-craft' );
		await act( async () => {
			window.dispatchEvent( new PopStateEvent( 'popstate' ) );
		} );
		expect( document.body.textContent ).toContain(
			'Leave with unsaved changes?'
		);
		expect( window.location.search ).toBe(
			'?page=webhook-craft&view=flow&flow=7'
		);

		await click( button( document.body, 'Discard changes' ) );
		expect( window.location.search ).toBe( '?page=webhook-craft' );
		expect( container.textContent ).toBe( 'Flows list' );
		unmount();
		window.history.replaceState( null, '', '/' );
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

		expect( section( container, 'Destination (1)' ) ).not.toBeNull();
		expect( button( container, 'Publish' )?.disabled ).toBe( true );
		await click( section( container, 'Destination (1)' ) );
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
		expect( button( container, 'Sending' )?.disabled ).toBe( true );
		await click( button( container, 'Save draft' ) );
		expect(
			String( client.sent[ client.sent.length - 1 ]?.body?.definition )
		).toContain( '"url":""' );
		expect( section( container, 'Destination (1)' ) ).not.toBeNull();
		unmount();
	} );
} );
