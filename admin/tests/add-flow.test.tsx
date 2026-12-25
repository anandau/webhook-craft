import { act } from 'react';

import { ApiError } from '../src/api/client';
import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { parseJson, JsonObject } from '../src/json/strict';
import { AddFlow } from '../src/screens/AddFlow';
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
	type,
} from './support';
import type { Sent } from './support';

const capabilities = {
	manageFlows: true,
	manageCredentials: false,
	viewLogs: true,
	sendTests: true,
	replay: true,
	manageSettings: true,
	viewSensitive: false,
};

async function catalogFixture(): Promise< Catalog > {
	return getCatalog(
		fakeClient( {
			'GET catalog': {
				...rawCatalog,
				triggers: [
					...rawCatalog.triggers.map( ( trigger ) => ( {
						...trigger,
						providers: [ 'event', 'post' ],
					} ) ),
					{
						id: 'wp.post.updated',
						label: 'Post updated',
						description: '',
						source: 'wp',
						options_schema: { type: 'object', properties: {} },
						providers: [ 'event', 'post' ],
					},
				],
				samples: {
					...rawCatalog.samples,
					'wp.post.updated': {
						'synthetic.post.basic': 'Sample post (synthetic)',
					},
				},
				providers: [
					{
						id: 'event',
						label: 'Event',
						fields: [
							{
								id: 'event.id',
								label: 'Event ID',
								type: 'string',
							},
							{
								id: 'event.old_status',
								label: 'Old status',
								type: 'string',
							},
						],
					},
					{
						id: 'post',
						label: 'Post',
						fields: [
							{
								id: 'post.id',
								label: 'Post ID',
								type: 'integer',
							},
							{
								id: 'post.title',
								label: 'Title',
								type: 'string',
							},
							{
								id: 'post.author_email',
								label: 'Author email',
								type: 'string',
								sensitivity: 'personal',
							},
							{ id: 'post.tags', label: 'Tags', type: 'array' },
						],
					},
				],
			},
		} )
	);
}

/**
 * The preview answer: the payload of the definition sent, with the sample's values. Only the
 * Post updated sample has an old status.
 *
 * @param entry Request.
 */
function previewAnswer( entry: Sent ) {
	const definition = parseJson(
		String( ( entry.body as { definition: string } ).definition )
	) as JsonObject;
	const payload = definition.get( 'payload' ) as JsonObject;
	const values: Record< string, unknown > = {
		'event.id': 'e-1',
		'post.id': 42,
		'post.title': 'Hello',
		'post.author_email': 'author@example.com',
	};
	if ( definition.get( 'trigger' )?.toString() !== undefined ) {
		const trigger = definition.get( 'trigger' ) as JsonObject;
		if ( trigger.get( 'id' ) === 'wp.post.updated' ) {
			values[ 'event.old_status' ] = 'draft';
		}
	}
	const out: Record< string, unknown > = {};
	let missing = false;
	for ( const item of payload.get( 'entries' ) as JsonObject[] ) {
		const value = item.get( 'value' ) as JsonObject;
		const ref = String( value.get( 'ref' ) );
		if ( ref in values ) {
			out[ String( item.get( 'key' ) ) ] = values[ ref ];
		} else if ( value.get( 'on_missing' ) !== 'omit' ) {
			missing = true;
		}
	}

	return {
		valid: ! missing,
		matched: true,
		payload_json: missing ? null : JSON.stringify( out ),
		request: null,
		redacted: false,
		trace: [],
		trace_truncated: false,
		warnings: [],
		errors: missing
			? [
					{
						code: 'webhook_craft_value_missing',
						pointer: '/payload/entries/1',
					},
				]
			: [],
	};
}

const REVISION = {
	id: 31,
	revision_no: 1,
	trigger_id: 'wp.post.published',
	created_at: '2026-12-25T10:00:00Z',
};

/**
 * The preview answer, held back for the sample checks (the previews whose missing fields are
 * left out) until the test releases them, in the order they were asked.
 *
 * @param entry Request.
 * @param held  Releases of the held checks.
 */
function holdChecks( entry: Sent, held: Array< () => void > ): unknown {
	const answer = previewAnswer( entry );
	if (
		! String(
			( entry.body as { definition: string } ).definition
		).includes( '"on_missing":"omit"' )
	) {
		return answer;
	}
	const hold = deferred< unknown >();
	held.push( () => hold.resolve( answer ) );
	return hold.promise;
}

/**
 * From the first step of a wizard opened with its trigger chosen to the review, with a
 * destination.
 *
 * @param container Container.
 */
async function toReview( container: HTMLElement ): Promise< void > {
	for ( let n = 0; n < 3; n++ ) {
		await click( button( container, 'Next' ) );
	}
	await type(
		field( container, 'Send to (HTTPS address)' ),
		'https://hooks.example.com/in'
	);
	await click( button( container, 'Next' ) );
	await click( button( container, 'Next' ) );
}

async function settle(): Promise< void > {
	await act( async () => {
		await new Promise( ( resolve ) => setTimeout( resolve, 450 ) );
	} );
	await flush();
}

function checkbox( label: string ): HTMLInputElement {
	const input = field( document.body, label );
	if ( ! ( input instanceof HTMLInputElement ) ) {
		throw new Error( `No checkbox ${ label }.` );
	}
	return input;
}

function stepButton( title: string ): HTMLButtonElement | null {
	return (
		Array.from(
			document.querySelectorAll< HTMLButtonElement >(
				'.webhook-craft-wizard-step'
			)
		).find(
			( entry ) => entry.querySelector( 'strong' )?.textContent === title
		) ?? null
	);
}

describe( 'add-flow wizard', () => {
	afterEach( () => {
		window.history.replaceState( null, '', '/' );
	} );

	it( 'builds a flow step by step, creates it in one request, then publishes and turns it on', async () => {
		const client = fakeClient( {
			'POST preview': previewAnswer,
			'POST flows': {
				...flowSummary( { id: 9, lock_version: 0 } ),
				issues: [],
			},
			'POST flows/9/publish': flowSummary( { id: 9, lock_version: 1 } ),
			'POST flows/9/enable': flowSummary( {
				id: 9,
				lock_version: 2,
				enabled: true,
			} ),
		} );
		const catalog = await catalogFixture();
		const { container, unmount } = await render(
			<AddFlow
				client={ client }
				catalog={ catalog }
				capabilities={ capabilities }
			/>
		);

		// Step 1: nothing goes further until a trigger is chosen.
		expect( button( container, 'Next' )?.disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'Choose a trigger to continue.'
		);
		expect( stepButton( 'Payload' )?.disabled ).toBe( true );
		await click(
			container.querySelector( '[data-trigger-id="wp.post.published"]' )
		);
		await flush();
		expect(
			container.querySelector( '.webhook-craft-trigger-card' )
				?.textContent
		).toContain( 'Post published' );
		await click( button( container, 'Next' ) );

		// Step 2: conditions are optional.
		expect( container.textContent ).toContain(
			'Send for every event, or only some?'
		);
		await click( button( container, 'Skip' ) );
		await settle();

		// Step 3: single values only; personal data and fields the sample lacks start unticked;
		// keys that would clash keep their provider.
		expect( container.textContent ).not.toContain( 'Tags' );
		expect( checkbox( 'Event ID' ).checked ).toBe( true );
		expect( checkbox( 'Title' ).checked ).toBe( true );
		expect( checkbox( 'Author email' ).checked ).toBe( false );
		expect( checkbox( 'Old status' ).checked ).toBe( false );
		expect( container.textContent ).toContain(
			'No value in the sample: this trigger may not set it.'
		);
		const keys = Array.from(
			container.querySelectorAll( '.webhook-craft-wizard-field code' ),
			( code ) => code.textContent
		);
		expect( keys ).toEqual( [
			'event_id',
			'old_status',
			'post_id',
			'title',
			'author_email',
		] );
		await click( checkbox( 'Author email' ) );
		await settle();
		expect(
			container.querySelector( '.webhook-craft-wizard-preview pre' )
				?.textContent
		).toContain( '"author_email": "author@example.com"' );
		// Every preview is of a copy with a placeholder address: nothing is ever sent.
		const previews = client.sent.filter(
			( entry ) => entry.path === 'preview'
		);
		expect( previews.length ).toBeGreaterThan( 0 );
		for ( const entry of previews ) {
			expect(
				( entry.body as { definition: string } ).definition
			).toContain( '"url":"https://example.com/webhook"' );
		}
		await click( button( container, 'Next' ) );

		// Step 4: a destination is needed.
		expect( button( container, 'Next' )?.disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'Enter the destination URL to continue.'
		);
		await type(
			field( container, 'Send to (HTTPS address)' ),
			'https://hooks.example.com/in'
		);
		await click( button( container, 'Next' ) );
		await click( button( container, 'Next' ) );

		// Step 6: review, name and turn on.
		expect( container.textContent ).toContain( 'Review and create' );
		expect( container.textContent ).toContain(
			'Left empty, the flow is named “Post published”.'
		);
		expect(
			Array.from(
				container.querySelectorAll(
					'.webhook-craft-wizard-summary dd'
				),
				( entry ) => entry.textContent
			)
		).toContain( 'hooks.example.com' );
		await type( field( container, 'Flow name' ), 'Posts to CRM' );
		await click( checkbox( 'Turn on sending now' ) );
		await click( button( container, 'Create flow' ) );
		await flush();

		const writes = client.sent.filter(
			( entry ) => entry.method === 'POST' && entry.path !== 'preview'
		);
		expect( writes.map( ( entry ) => entry.path ) ).toEqual( [
			'flows',
			'flows/9/publish',
			'flows/9/enable',
		] );
		const created = writes[ 0 ]?.body as {
			name: string;
			definition: string;
		};
		expect( created.name ).toBe( 'Posts to CRM' );
		const definition = parseJson( created.definition ) as JsonObject;
		expect( JSON.stringify( definition.get( 'conditions' ) ) ).toBe(
			'null'
		);
		expect( created.definition ).toContain(
			'"payload":{"kind":"object","entries":[' +
				'{"key":"event_id","value":{"kind":"field","ref":"event.id"}},' +
				'{"key":"post_id","value":{"kind":"field","ref":"post.id"}},' +
				'{"key":"title","value":{"kind":"field","ref":"post.title"}},' +
				'{"key":"author_email","value":{"kind":"field","ref":"post.author_email"}}]}'
		);
		expect( created.definition ).toContain(
			'"url":"https://hooks.example.com/in"'
		);
		expect( writes[ 1 ]?.body ).toEqual( { lock_version: 0 } );
		expect( writes[ 2 ]?.body ).toEqual( { lock_version: 1 } );

		expect( container.textContent ).toContain(
			'It is published and sending is on'
		);
		await click( button( container, 'Send a test now' ) );
		expect( window.location.search ).toBe( '?view=flow&flow=9&test=1' );
		unmount();
	} );

	it( 'keeps a flow with problems as a draft instead of publishing it', async () => {
		const client = fakeClient( {
			'POST preview': previewAnswer,
			'POST flows': {
				...flowSummary( { id: 9, lock_version: 0 } ),
				issues: [
					{
						code: 'webhook_craft_invalid_url',
						pointer: '/destination/url',
					},
				],
			},
		} );
		const catalog = await catalogFixture();
		const { container, unmount } = await render(
			<AddFlow
				client={ client }
				catalog={ catalog }
				capabilities={ capabilities }
				trigger="wp.post.published"
			/>
		);

		// A starter example opens with its trigger chosen.
		expect( button( container, 'Next' )?.disabled ).toBe( false );
		for ( const step of [ 'Conditions', 'Payload', 'Destination' ] ) {
			await click( button( container, 'Next' ) );
			expect(
				container.querySelector( '[aria-current="step"] strong' )
					?.textContent
			).toBe( step );
		}
		await type(
			field( container, 'Send to (HTTPS address)' ),
			'https://hooks.example.com/in'
		);
		await click( button( container, 'Next' ) );
		await click( button( container, 'Next' ) );
		await click( checkbox( 'Turn on sending now' ) );
		await click( button( container, 'Create flow' ) );
		await flush();

		expect(
			client.sent
				.filter( ( entry ) => entry.path !== 'preview' )
				.map( ( entry ) => entry.path )
		).toEqual( [ 'flows' ] );
		expect( container.textContent ).toContain(
			'It has 1 problem to fix in the editor before it can be published.'
		);
		expect( button( container, 'Send a test now' ) ).toBeNull();
		await click( button( container, 'Open in the editor' ) );
		expect( window.location.search ).toBe( '?view=flow&flow=9' );
		unmount();
	} );

	it.each( [
		{
			case: 'publishing is refused',
			publish: new ApiError( 'webhook_craft_definition_invalid', 422 ),
			enable: null,
			read: { enabled: false, active_revision: null },
			says: 'It is saved as a draft, but publishing it failed:',
			test: false,
		},
		{
			case: 'turning sending on is refused after publishing',
			publish: null,
			enable: new ApiError( 'webhook_craft_master_key_missing', 409 ),
			read: { enabled: false, active_revision: REVISION },
			says: 'It is published, but turning sending on failed:',
			test: true,
		},
		{
			case: 'the answer to turning sending on is lost, though it was applied',
			publish: null,
			enable: new TypeError( 'Failed to fetch' ),
			read: { enabled: true, active_revision: REVISION },
			says: 'It is published and sending is on',
			test: true,
		},
		{
			case: 'the state cannot be read back',
			publish: null,
			enable: new TypeError( 'Failed to fetch' ),
			read: null,
			says: 'could not be checked; open it in the editor to see.',
			test: false,
		},
	] )(
		'reports the state read back when $case',
		async ( { publish, enable, read, says, test } ) => {
			const answers: Record< string, unknown > = {
				'POST preview': previewAnswer,
				'POST flows': {
					...flowSummary( { id: 9, lock_version: 0 } ),
					issues: [],
				},
				'POST flows/9/publish': () =>
					publish === null
						? flowSummary( { id: 9, lock_version: 1 } )
						: Promise.reject( publish ),
				'POST flows/9/enable': () => Promise.reject( enable ),
			};
			if ( read !== null ) {
				answers[ 'GET flows/9' ] = {
					...flowSummary( { id: 9, ...read } ),
					definition: null,
					definition_source: 'active',
					issues: [],
				};
			}
			const client = fakeClient(
				answers as Parameters< typeof fakeClient >[ 0 ]
			);
			const catalog = await catalogFixture();
			const { container, unmount } = await render(
				<AddFlow
					client={ client }
					catalog={ catalog }
					capabilities={ capabilities }
					trigger="wp.post.published"
				/>
			);
			await toReview( container );
			await click( checkbox( 'Turn on sending now' ) );
			await click( button( container, 'Create flow' ) );
			await flush();

			expect( container.textContent ).toContain( says );
			expect( container.textContent ).not.toContain(
				'It is saved as a draft. Nothing is sent'
			);
			expect( button( container, 'Send a test now' ) !== null ).toBe(
				test
			);
			unmount();
		}
	);

	it( 'keeps a field choice made while the sample check runs', async () => {
		const held: Array< () => void > = [];
		const client = fakeClient( {
			'POST preview': ( entry: Sent ) => holdChecks( entry, held ),
		} );
		const catalog = await catalogFixture();
		const { container, unmount } = await render(
			<AddFlow
				client={ client }
				catalog={ catalog }
				capabilities={ capabilities }
				trigger="wp.post.published"
			/>
		);
		await click( button( container, 'Next' ) );
		await click( button( container, 'Next' ) );
		await settle();

		// Before the check answers, every non-personal field is ticked; the administrator
		// unticks and ticks Old status again.
		expect( checkbox( 'Old status' ).checked ).toBe( true );
		await click( checkbox( 'Old status' ) );
		await click( checkbox( 'Old status' ) );
		expect( held ).toHaveLength( 1 );
		await act( async () => held[ 0 ]?.() );
		await flush();

		// The sample has no old status, but the choice made stands.
		expect( checkbox( 'Old status' ).checked ).toBe( true );
		expect( container.textContent ).toContain(
			'No value in the sample: this trigger may not set it.'
		);
		unmount();
	} );

	it( 'ignores the sample check of a trigger no longer chosen', async () => {
		const held: Array< () => void > = [];
		const client = fakeClient( {
			'POST preview': ( entry: Sent ) => holdChecks( entry, held ),
		} );
		const catalog = await catalogFixture();
		const { container, unmount } = await render(
			<AddFlow
				client={ client }
				catalog={ catalog }
				capabilities={ capabilities }
				trigger="wp.post.published"
			/>
		);
		await click( button( container, 'Change trigger…' ) );
		await click(
			document.body.querySelector( '[data-trigger-id="wp.post.updated"]' )
		);
		expect( held ).toHaveLength( 2 );
		// The new trigger's check answers first, then the old one's, which lacks old status.
		await act( async () => held[ 1 ]?.() );
		await act( async () => held[ 0 ]?.() );
		await flush();

		await click( button( container, 'Next' ) );
		await click( button( container, 'Next' ) );
		await settle();
		expect( checkbox( 'Old status' ).checked ).toBe( true );
		expect( container.textContent ).not.toContain(
			'No value in the sample'
		);
		unmount();
	} );

	it( 'saves the flow as a draft and opens the editor', async () => {
		const client = fakeClient( {
			'POST preview': previewAnswer,
			'POST flows': {
				...flowSummary( { id: 9, lock_version: 0 } ),
				issues: [],
			},
		} );
		const catalog = await catalogFixture();
		const { container, unmount } = await render(
			<AddFlow
				client={ client }
				catalog={ catalog }
				capabilities={ capabilities }
				trigger="wp.post.published"
			/>
		);
		await click( button( container, 'Save as draft and exit' ) );
		await flush();

		const created = client.sent.find( ( entry ) => entry.path === 'flows' );
		expect( ( created?.body as { name: string } ).name ).toBe(
			'Post published'
		);
		expect( window.location.search ).toBe( '?view=flow&flow=9' );
		unmount();
	} );
} );
