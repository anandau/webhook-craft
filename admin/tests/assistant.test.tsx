/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { act } from 'react';

/**
 * Internal dependencies
 */
import { parseProposal } from '../src/api/assistant';
import { ApiError } from '../src/api/client';
import { getCatalog, parsePreview } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { disclosure } from '../src/assistant/AssistantPanel';
import { FieldAssistantContext } from '../src/assistant/context';
import type { FieldAssistant } from '../src/assistant/context';
import { CreateWithAi } from '../src/assistant/CreateWithAi';
import { PayloadBuilder } from '../src/editor/builders';
import { rootScope } from '../src/editor/scope';
import { SamplePreviewContext } from '../src/editor/stepValues';
import type { SamplePreview } from '../src/editor/stepValues';
import { parseJson, stringifyJson } from '../src/json/strict';
import type { JsonObject, JsonValue } from '../src/json/strict';
import { FlowsList } from '../src/screens/FlowsList';
import { builderCatalog } from './builder-catalog';
import {
	button,
	click,
	fakeClient,
	field,
	flush,
	render,
	type,
} from './support';
import type { Sent } from './support';

let catalog: Catalog;

beforeAll( async () => {
	catalog = await getCatalog(
		fakeClient( { 'GET catalog': builderCatalog } )
	);
} );

afterEach( () => {
	window.history.replaceState( null, '', '/' );
	document.body.innerHTML = '';
} );

const PROVIDER = { id: 'fake', name: 'Fake provider' };

function chainProposal( lock: number, steps: string ) {
	return {
		schema_version: 1,
		target: 'field_chain',
		flow_id: 7,
		base_lock_version: lock,
		candidate_json: '{"schema_version":1}',
		destination_configured: true,
		assumptions: [ 'The title is plain text.' ],
		unresolved: [],
		warnings: [],
		issues: [],
		diff: {
			operations: [
				{ op: 'add', pointer: '/payload/entries/0/value/transforms' },
			],
			truncated: false,
		},
		field: { path: '/payload/entries/0/value', transforms_json: steps },
		provider: PROVIDER,
		model: 'fake-model-1',
	};
}

const sampled = parsePreview( {
	valid: true,
	matched: true,
	payload_json: '{"value":"HELLO"}',
	request: null,
	redacted: false,
	trace: [],
	trace_truncated: false,
	warnings: [],
	errors: [],
} );

type SaveField = FieldAssistant[ 'applyField' ];

/**
 * The payload builder with the assistant, as the editor provides it: applying saves through
 * `save` and, once saved, shows the field's new value.
 *
 * @param props           Props.
 * @param props.assistant The assistant, without its save.
 * @param props.run       Sample preview.
 * @param props.save      The save.
 */
function Harness( {
	assistant,
	run,
	save = () => Promise.resolve(),
}: {
	assistant: Omit< FieldAssistant, 'applyField' >;
	run: SamplePreview;
	save?: SaveField;
} ) {
	const [ value, setValue ] = useState< JsonValue >( () =>
		parseJson(
			'{"kind":"object","entries":[{"key":"title","value":{"kind":"field","ref":"post.title"}}]}'
		)
	);
	const applyField: SaveField = async ( index, node, lock ) => {
		await save( index, node, lock );
		setValue( ( previous ) => {
			const root = previous as JsonObject;
			const entries = root.get( 'entries' ) as JsonValue[];
			return root.with(
				'entries',
				entries.map( ( entry, at ) =>
					at === index
						? ( entry as JsonObject ).with( 'value', node )
						: entry
				)
			);
		} );
	};

	return (
		<FieldAssistantContext.Provider value={ { ...assistant, applyField } }>
			<SamplePreviewContext.Provider value={ run }>
				<PayloadBuilder
					value={ value }
					onChange={ setValue }
					catalog={ catalog }
					scope={ rootScope( catalog, 'wp.post.published' ) }
				/>
				<output>{ stringifyJson( value ) }</output>
			</SamplePreviewContext.Provider>
		</FieldAssistantContext.Provider>
	);
}

const UNCHANGED =
	'{"kind":"object","entries":[{"key":"title","value":{"kind":"field","ref":"post.title"}}]}';
const APPLY = 'Use these steps and save the draft';

/** Lets delayed previews run and settle. */
async function settle(): Promise< void > {
	await act( async () => {
		await new Promise( ( resolve ) => setTimeout( resolve, 450 ) );
	} );
	await flush();
}

function panel(): HTMLElement {
	const found = document.body.querySelector< HTMLElement >(
		'.webhook-craft-assistant'
	);
	if ( found === null ) {
		throw new Error( 'No assistant panel.' );
	}
	return found;
}

async function ask( text: string ): Promise< void > {
	await type( field( panel(), 'What do you want?' ), text );
	await click( button( panel(), 'Propose' ) );
	await flush();
}

describe( 'AI assistant', () => {
	it( 'reads a proposal and never trusts unexpected members', () => {
		const proposal = parseProposal(
			chainProposal( 4, '[{"id":"text.upper","options":{}}]' )
		);
		expect( proposal.target ).toBe( 'field_chain' );
		expect( proposal.baseLockVersion ).toBe( 4 );
		expect( proposal.field ).toEqual( {
			path: '/payload/entries/0/value',
			transformsJson: '[{"id":"text.upper","options":{}}]',
		} );
		expect( proposal.diff?.operations ).toEqual( [
			{ op: 'add', pointer: '/payload/entries/0/value/transforms' },
		] );

		const odd = parseProposal( {
			target: 'publish',
			candidate_json: 5,
			assumptions: [ 'ok', 3 ],
			warnings: [ { code: 'x', pointer: '/a' }, 'y' ],
			diff: { operations: [ { op: 'delete', pointer: '/a' } ] },
		} );
		expect( odd.target ).toBe( 'new_flow' );
		expect( odd.candidateJson ).toBe( '' );
		expect( odd.assumptions ).toEqual( [ 'ok' ] );
		expect( odd.warnings ).toEqual( [ { code: 'x', pointer: '/a' } ] );
		expect( odd.diff?.operations ).toEqual( [] );
	} );

	it( 'says what is sent and to which provider', () => {
		expect( disclosure( [ PROVIDER ] ) ).toContain(
			'are sent to Fake provider, which may charge for it'
		);
		expect( disclosure( [ PROVIDER ] ) ).toContain(
			'The plugin adds no orders, customers, deliveries or credentials, so do not type personal data or secrets'
		);
	} );

	it( 'proposes formatting for a field, previews it on sample data and saves it at the proposal’s lock version', async () => {
		const client = fakeClient( {
			'POST ai/proposals': chainProposal(
				4,
				'[{"id":"text.upper","options":{}}]'
			),
		} );
		const payloads: string[] = [];
		const run: SamplePreview = ( payload: JsonObject ) => {
			payloads.push( stringifyJson( payload ) );
			return Promise.resolve( sampled );
		};
		const saves: [ number, string, number ][] = [];
		const { container, unmount } = await render(
			<Harness
				assistant={ {
					client,
					flowId: 7,
					lockVersion: 4,
					unsaved: false,
					providers: [ PROVIDER ],
				} }
				run={ run }
				save={ ( index, node, lock ) => {
					saves.push( [ index, stringifyJson( node ), lock ] );
					return Promise.resolve();
				} }
			/>
		);
		await click( button( container, 'Edit title' ) );
		await click( button( document.body, 'Ask AI to format this field' ) );
		expect( panel().textContent ).toContain( 'sent to Fake provider' );
		await ask( 'Write it in capitals' );

		expect( client.sent[ client.sent.length - 1 ] ).toEqual< Sent >( {
			method: 'POST',
			path: 'ai/proposals',
			body: {
				text: 'Write it in capitals',
				target: 'field_chain',
				flow_id: 7,
				lock_version: 4,
				path: '/payload/entries/0/value',
			},
			query: undefined,
		} );
		await settle();
		const review = panel().textContent ?? '';
		expect( review ).toContain(
			'Proposed by Fake provider (fake-model-1)'
		);
		expect( review ).toContain( 'Uppercase' );
		expect( review ).toContain( 'Takes string, sends string.' );
		expect( review ).toContain( 'The title is plain text.' );
		expect( review ).toContain( 'Added: Payload → entry 1' );
		expect( review ).toContain( '"value": "HELLO"' );
		expect( payloads ).toContainEqual(
			'{"kind":"object","entries":[{"key":"value","value":{"kind":"field","ref":"post.title","transforms":[{"id":"text.upper","options":{}}]}}]}'
		);
		// Nothing is saved by asking or by the preview.
		expect(
			client.sent.filter( ( entry ) => entry.path !== 'ai/proposals' )
		).toEqual( [] );

		await click( button( panel(), APPLY ) );
		// Saved at once, at the lock version the proposal was made from (D102).
		expect( saves ).toEqual( [
			[
				0,
				'{"kind":"field","ref":"post.title","transforms":[{"id":"text.upper","options":{}}]}',
				4,
			],
		] );
		expect(
			document.body.querySelector( '.webhook-craft-assistant' )
		).toBe( null );
		expect( document.body.querySelector( 'output' )?.textContent ).toBe(
			'{"kind":"object","entries":[{"key":"title","value":{"kind":"field","ref":"post.title","transforms":[{"id":"text.upper","options":{}}]}}]}'
		);
		unmount();
	} );

	it( 'refuses a proposal made from another version of the draft, before or at saving', async () => {
		const refused = async ( lock: number, save: SaveField ) => {
			const client = fakeClient( {
				'POST ai/proposals': chainProposal(
					lock,
					'[{"id":"text.upper","options":{}}]'
				),
			} );
			const { container, unmount } = await render(
				<Harness
					assistant={ {
						client,
						flowId: 7,
						lockVersion: 4,
						unsaved: false,
						providers: [ PROVIDER ],
					} }
					run={ () => Promise.resolve( sampled ) }
					save={ save }
				/>
			);
			await click( button( container, 'Edit title' ) );
			await click(
				button( document.body, 'Ask AI to format this field' )
			);
			await ask( 'Capitals' );
			await settle();
			await click( button( panel(), APPLY ) );

			expect( panel().textContent ).toContain(
				'The draft changed since this proposal. Close this, reload the flow and ask again.'
			);
			expect( document.body.querySelector( 'output' )?.textContent ).toBe(
				UNCHANGED
			);
			unmount();
			document.body.innerHTML = '';
		};

		// Made from an older version than the editor's: refused without saving.
		const saves: number[] = [];
		await refused( 3, ( _index, _node, lock ) => {
			saves.push( lock );
			return Promise.resolve();
		} );
		expect( saves ).toEqual( [] );

		// Someone saved after the proposal: the save route refuses it.
		await refused( 4, () =>
			Promise.reject( new ApiError( 'webhook_craft_flow_conflict', 409 ) )
		);
	} );

	it( 'shows every setting of the proposed steps, even one the sample does not reveal', async () => {
		const client = fakeClient( {
			'POST ai/proposals': chainProposal(
				4,
				'[{"id":"text.replace","options":{"search":"Draft:","replace":""}},{"id":"text.truncate","options":{"length":40}}]'
			),
		} );
		const { container, unmount } = await render(
			<Harness
				assistant={ {
					client,
					flowId: 7,
					lockVersion: 4,
					unsaved: false,
					providers: [ PROVIDER ],
				} }
				run={ () => Promise.resolve( sampled ) }
			/>
		);
		await click( button( container, 'Edit title' ) );
		await click( button( document.body, 'Ask AI to format this field' ) );
		await ask( 'Drop the Draft: prefix and keep it short' );
		await settle();

		const steps = Array.from(
			panel().querySelectorAll(
				'.webhook-craft-assistant-section ol > li'
			)
		).map( ( step ) => step.textContent );
		expect( steps[ 0 ] ).toContain( 'search: "Draft:"' );
		expect( steps[ 0 ] ).toContain( 'replace: ""' );
		expect( steps[ 1 ] ).toContain( 'length: 40' );
		unmount();
	} );

	it( 'waits for unsaved changes to be saved before asking', async () => {
		const client = fakeClient( {} );
		const { container, unmount } = await render(
			<Harness
				assistant={ {
					client,
					flowId: 7,
					lockVersion: 4,
					unsaved: true,
					providers: [ PROVIDER ],
				} }
				run={ null }
			/>
		);
		await click( button( container, 'Edit title' ) );
		const offer = button( document.body, 'Ask AI to format this field' );
		expect( offer?.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( document.body.textContent ).toContain(
			'Save the draft first: the assistant works on the saved draft.'
		);
		await click( offer );
		expect(
			document.body.querySelector( '.webhook-craft-assistant' )
		).toBe( null );
		expect( client.sent ).toEqual( [] );
		unmount();
	} );

	it( 'shows a failure in the panel and keeps the request for another try', async () => {
		const client = fakeClient( {
			'POST ai/proposals': new ApiError(
				'webhook_craft_ai_quota_reached',
				429
			),
		} );
		const { container, unmount } = await render(
			<Harness
				assistant={ {
					client,
					flowId: 7,
					lockVersion: 4,
					unsaved: false,
					providers: [ PROVIDER ],
				} }
				run={ null }
			/>
		);
		await click( button( container, 'Edit title' ) );
		await click( button( document.body, 'Ask AI to format this field' ) );
		await ask( 'Capitals' );

		expect( panel().textContent ).toContain(
			'You have asked the AI assistant 10 times in the last hour.'
		);
		expect(
			( field( panel(), 'What do you want?' ) as HTMLTextAreaElement )
				.value
		).toBe( 'Capitals' );
		unmount();
	} );

	it( 'offers Ask AI only when the assistant is ready', async () => {
		const { container, unmount } = await render(
			<SamplePreviewContext.Provider value={ null }>
				<PayloadBuilder
					value={ parseJson(
						'{"kind":"object","entries":[{"key":"title","value":{"kind":"field","ref":"post.title"}}]}'
					) }
					onChange={ () => undefined }
					catalog={ catalog }
					scope={ rootScope( catalog, 'wp.post.published' ) }
				/>
			</SamplePreviewContext.Provider>
		);
		await click( button( container, 'Edit title' ) );
		expect(
			button( document.body, 'Ask AI to format this field' )
		).toBeNull();
		unmount();
	} );

	it( 'offers Create with AI on the Flows list only when the assistant is ready', async () => {
		const empty = {
			'GET flows': {
				items: [],
				total: 0,
				views: {
					all: 0,
					enabled: 0,
					disabled: 0,
					failing: 0,
					unpublished: 0,
				},
			},
		};
		const off = await render(
			<FlowsList
				client={ fakeClient( empty ) }
				triggers={ catalog.triggers }
			/>
		);
		await flush();
		expect( button( off.container, 'Create with AI' ) ).toBeNull();
		expect(
			button( off.container, 'Describe it to the AI assistant' )
		).toBeNull();
		off.unmount();

		const on = await render(
			<FlowsList
				client={ fakeClient( empty ) }
				triggers={ catalog.triggers }
				assistant={ { catalog, providers: [ PROVIDER ] } }
			/>
		);
		await flush();
		expect( button( on.container, 'Create with AI' ) ).not.toBeNull();
		await click(
			button( on.container, 'Describe it to the AI assistant' )
		);
		expect( panel().textContent ).toContain( 'Create a flow with AI' );
		on.unmount();
	} );

	it( 'creates a disabled draft flow from a proposal, with an empty destination', async () => {
		const candidate =
			'{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"conditions":null,"payload":{"kind":"object","entries":[{"key":"title","value":{"kind":"field","ref":"post.title"}}]},"delivery":{"max_attempts":5,"retry_mode":"safe_only","missing_value_policy":"error"}}';
		const client = fakeClient( {
			'POST ai/proposals': {
				schema_version: 1,
				target: 'new_flow',
				flow_id: null,
				base_lock_version: null,
				candidate_json: candidate,
				destination_configured: false,
				assumptions: [],
				unresolved: [
					'Enter the destination URL, and its authentication if the receiver needs it.',
				],
				warnings: [
					{
						code: 'webhook_craft_ai_destination_ignored',
						pointer: '/destination',
					},
				],
				issues: [
					{
						code: 'webhook_craft_required',
						pointer: '/destination/url',
					},
				],
				diff: null,
				provider: PROVIDER,
				model: 'fake-model-1',
			},
			'POST preview': {
				valid: true,
				matched: true,
				payload_json: '{"title":"Sample post"}',
				request: null,
				redacted: false,
				trace: [],
				trace_truncated: false,
				warnings: [],
				errors: [],
			},
			'POST flows': ( sent: Sent ) => ( {
				id: 12,
				name: sent.body?.name,
				enabled: false,
				lock_version: 1,
				has_draft: true,
				active_revision: null,
				trigger_id: 'wp.post.published',
				updated_at: '2026-12-26 10:00:00',
				issues: [],
			} ),
		} );
		const { unmount } = await render(
			<CreateWithAi
				client={ client }
				catalog={ catalog }
				providers={ [ PROVIDER ] }
				onClose={ () => undefined }
			/>
		);
		await ask( 'Send new posts with their title' );
		await flush();

		const review = panel().textContent ?? '';
		expect( review ).toContain( 'Still to do' );
		expect( review ).toContain( 'Enter the destination URL' );
		expect( review ).toContain(
			'A destination from the proposal was left out.'
		);
		expect( review ).toContain( '"title": "Sample post"' );

		// The preview uses a stand-in address and never the proposal's own destination.
		const previewed = client.sent.find(
			( entry ) => entry.path === 'preview'
		);
		expect(
			JSON.parse( String( previewed?.body?.definition ) ).destination.url
		).toBe( 'https://example.com/webhook' );
		expect( previewed?.body?.sample ).toEqual( {
			synthetic: 'synthetic.post.basic',
		} );

		await type( field( panel(), 'Flow name' ), 'New posts to CRM' );
		await click( button( panel(), 'Create draft flow' ) );
		const created = client.sent.find(
			( entry ) => entry.method === 'POST' && entry.path === 'flows'
		);
		expect( created?.body?.name ).toBe( 'New posts to CRM' );
		const definition = JSON.parse( String( created?.body?.definition ) );
		expect( definition.destination.url ).toBe( '' );
		expect( definition.destination.authentication ).toEqual( {
			type: 'none',
		} );
		expect( definition.payload ).toEqual( JSON.parse( candidate ).payload );
		// Only a draft: nothing is published or switched on.
		expect(
			client.sent.filter( ( entry ) =>
				/publish|enable/.test( entry.path )
			)
		).toEqual( [] );
		expect( window.location.search ).toBe( '?view=flow&flow=12' );
		unmount();
	} );
} );
