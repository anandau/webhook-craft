import { ApiError } from '../src/api/client';
import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import {
	definitionChanges,
	hostOf,
	sectionSummaries,
} from '../src/editor/sections';
import { readDefinition } from '../src/editor/model';
import type { JsonObject } from '../src/json/strict';
import { FlowEditor } from '../src/screens/FlowEditor';
import {
	button,
	catalog as rawCatalog,
	click,
	fakeClient,
	flowSummary,
	flush,
	render,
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

const LIVE =
	'{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"conditions":null,' +
	'"payload":{"kind":"object","entries":[{"key":"id","value":{"kind":"field","ref":"post.id"}},{"key":"title","value":{"kind":"field","ref":"post.title"}}]},' +
	'"destination":{"url":"https://hooks.example.com/in?token=secret","method":"POST","body_format":"json","headers":[],"query":[],"authentication":{"type":"none"},"timeout_seconds":15},' +
	'"delivery":{"max_attempts":3,"retry_mode":"safe_only","missing_value_policy":"error"}}';

const DRAFT = LIVE.replace(
	'{"key":"title","value":{"kind":"field","ref":"post.title"}}',
	'{"key":"title","value":{"kind":"field","ref":"post.excerpt"}},{"key":"phone","value":{"kind":"literal","value":"x"}}'
)
	.replace( '"max_attempts":3', '"max_attempts":5' )
	.replace(
		'"conditions":null',
		'"conditions":{"kind":"group","mode":"any","children":[{"kind":"compare"},{"kind":"compare"}]}'
	)
	.replace(
		'https://hooks.example.com/in?token=secret',
		'https://crm.example.net/hook?token=other'
	);

async function catalogFixture(): Promise< Catalog > {
	return getCatalog( fakeClient( { 'GET catalog': rawCatalog } ) );
}

function tree( text: string ): JsonObject {
	const root = readDefinition( text );
	if ( root === null ) {
		throw new Error( 'Not a definition.' );
	}
	return root;
}

describe( 'section summaries and changes', () => {
	it( 'sums up each section in plain words', async () => {
		const summaries = sectionSummaries(
			tree( LIVE ),
			await catalogFixture()
		);
		expect( summaries ).toEqual( {
			trigger: 'Post published',
			conditions: 'Every event',
			payload: '2 fields',
			destination: 'hooks.example.com',
			delivery: 'Up to 3 attempts',
		} );
		expect(
			sectionSummaries( tree( DRAFT ), await catalogFixture() ).conditions
		).toBe( '2 conditions, any can match' );
	} );

	it( 'names hosts only, never the path or query', () => {
		expect(
			hostOf( 'https://user:pass@hooks.example.com:8443/in?x=1' )
		).toBe( 'hooks.example.com:8443' );
		expect( hostOf( 'not a url' ) ).toBeNull();
		expect( hostOf( '' ) ).toBeNull();
	} );

	it( 'lists what the draft changes, section by section, without the address path', async () => {
		const changes = definitionChanges(
			tree( LIVE ),
			tree( DRAFT ),
			await catalogFixture()
		);
		expect( changes ).toEqual( [
			{
				section: 'conditions',
				text: 'Every event → 2 conditions, any can match',
			},
			{ section: 'payload', text: 'Added “phone”' },
			{ section: 'payload', text: 'Changed “title”' },
			{
				section: 'destination',
				text: 'Address: hooks.example.com → crm.example.net',
			},
			{ section: 'delivery', text: 'Attempts: 3 → 5' },
		] );
		expect( JSON.stringify( changes ) ).not.toContain( 'token' );
		expect(
			definitionChanges(
				tree( LIVE ),
				tree( LIVE ),
				await catalogFixture()
			)
		).toEqual( [] );
	} );

	it( 'names a removed field and a moved one', async () => {
		const removed = LIVE.replace(
			',{"key":"title","value":{"kind":"field","ref":"post.title"}}',
			''
		);
		const moved = LIVE.replace(
			'[{"key":"id","value":{"kind":"field","ref":"post.id"}},{"key":"title","value":{"kind":"field","ref":"post.title"}}]',
			'[{"key":"title","value":{"kind":"field","ref":"post.title"}},{"key":"id","value":{"kind":"field","ref":"post.id"}}]'
		);
		const catalog = await catalogFixture();
		expect(
			definitionChanges( tree( LIVE ), tree( removed ), catalog )
		).toEqual( [ { section: 'payload', text: 'Removed “title”' } ] );
		expect(
			definitionChanges( tree( LIVE ), tree( moved ), catalog )
		).toEqual( [ { section: 'payload', text: 'Fields reordered' } ] );
	} );
} );

describe( 'editor versions', () => {
	const revision = {
		id: 11,
		revision_no: 2,
		trigger_id: 'wp.post.published',
		created_at: '2026-12-20T10:00:00Z',
	};
	const edited = {
		...flowSummary( {
			active_revision: revision,
			enabled: true,
			destination_host: 'hooks.example.com',
		} ),
		definition: DRAFT,
		definition_source: 'draft',
		issues: [],
	};

	it( 'shows the status, the sections with summaries and a live flow’s menu', async () => {
		const { container, unmount } = await render(
			<FlowEditor
				client={ fakeClient( { 'GET flows/7': edited } ) }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		expect(
			button( container, 'Status: Live, with unpublished edits' )
				?.textContent
		).toBe( 'Live · edited' );
		const sections = Array.from(
			container.querySelectorAll( '[role="tab"]' )
		).map( ( tab ) => tab.textContent );
		expect( sections ).toEqual( [
			'TriggerPost published',
			'Conditions2 conditions, any can match',
			'Payload3 fields',
			'Destinationcrm.example.net',
			'DeliveryUp to 5 attempts',
		] );
		expect(
			container
				.querySelector( '[role="switch"]' )
				?.getAttribute( 'aria-checked' )
		).toBe( 'true' );
		expect( button( container, 'Publish changes' )?.disabled ).toBe(
			false
		);
		unmount();
	} );

	it( 'discards the edits after asking, and shows the live version again', async () => {
		let current: unknown = edited;
		const client = fakeClient( {
			'GET flows/7': () => current,
			'POST flows/7/discard': () => {
				current = {
					...flowSummary( {
						active_revision: revision,
						enabled: true,
						has_draft: false,
						lock_version: 4,
					} ),
					definition: LIVE,
					definition_source: 'active',
					issues: [],
				};
				return flowSummary( {
					active_revision: revision,
					has_draft: false,
					lock_version: 4,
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

		await click( button( container, 'More actions' ) );
		await click( button( document.body, 'Discard edits…' ) );
		expect( client.sent.some( ( each ) => each.method === 'POST' ) ).toBe(
			false
		);
		await click( button( document.body, 'Discard edits' ) );
		await flush();

		const discard = client.sent.find(
			( each ) => each.path === 'flows/7/discard'
		);
		expect( discard?.body ).toEqual( { lock_version: 3 } );
		expect( container.textContent ).toContain(
			'Edits discarded. The draft is the live version again.'
		);
		expect(
			button( container, 'Status: Live, up to date' )?.textContent
		).toBe( 'Live' );
		expect( container.textContent ).toContain( 'Up to 3 attempts' );
		unmount();
	} );

	it( 'keeps a discard that succeeded when reading the live version fails, and only reads again', async () => {
		const live = {
			...flowSummary( {
				active_revision: revision,
				enabled: true,
				has_draft: false,
				lock_version: 4,
			} ),
			definition: LIVE,
			definition_source: 'active',
			issues: [],
		};
		let reads = 0;
		const client = fakeClient( {
			'GET flows/7': () => {
				reads += 1;
				if ( reads === 1 ) {
					return edited;
				}
				return reads === 2
					? new ApiError( 'temporary_read_failure', 503 )
					: live;
			},
			'POST flows/7/discard': flowSummary( {
				active_revision: revision,
				enabled: true,
				has_draft: false,
				lock_version: 4,
			} ),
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

		await click( button( container, 'More actions' ) );
		await click( button( document.body, 'Discard edits…' ) );
		await click( button( document.body, 'Discard edits' ) );
		await flush();

		// The discard is kept; nothing can be saved or published from the stale screen.
		expect( container.textContent ).toContain(
			'The edits were discarded, but the live version could not be loaded.'
		);
		expect( button( container, 'Save draft' )?.disabled ).toBe( true );
		expect( button( container, 'Publish changes' )?.disabled ).toBe( true );
		expect( button( container, 'Sending' )?.disabled ).toBe( true );

		await click( button( container, 'Reload' ) );
		await flush();

		expect(
			client.sent.filter( ( each ) => each.path === 'flows/7/discard' )
		).toHaveLength( 1 );
		expect(
			client.sent.filter( ( each ) => each.method !== 'GET' )
		).toHaveLength( 1 );
		expect( container.textContent ).not.toContain( 'could not be loaded' );
		expect(
			button( container, 'Status: Live, up to date' )?.textContent
		).toBe( 'Live' );
		expect( container.textContent ).toContain( 'Up to 3 attempts' );
		expect( button( container, 'Sending' )?.disabled ).toBe( false );
		unmount();
	} );

	it( 'lists the revisions and opens one read-only', async () => {
		const client = fakeClient( {
			'GET flows/7': edited,
			'GET flows/7/revisions': {
				items: [
					{ ...revision, active: true },
					{
						id: 10,
						revision_no: 1,
						trigger_id: 'wp.post.published',
						created_at: '2026-12-18T10:00:00Z',
						active: false,
					},
				],
				total: 2,
			},
			'GET flows/7/revisions/10': {
				id: 10,
				revision_no: 1,
				trigger_id: 'wp.post.published',
				created_at: '2026-12-18T10:00:00Z',
				active: false,
				definition: LIVE,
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

		await click( button( container, 'More actions' ) );
		await click( button( document.body, 'Revisions (2)' ) );
		await flush();
		const panel = document.querySelector(
			'.webhook-craft-revisions'
		) as HTMLElement;
		expect( panel.textContent ).toContain( 'Revision 2Live' );
		await click( panel.querySelectorAll( 'li button' )[ 1 ] ?? null );
		await flush();

		const view = document.querySelector(
			'.webhook-craft-version-modal'
		) as HTMLElement;
		expect( view.textContent ).toContain( 'Revision 1' );
		expect( view.textContent ).toContain( 'An earlier published version.' );
		expect( view.textContent ).toContain( 'Up to 3 attempts' );
		// Viewing writes nothing.
		expect( client.sent.every( ( each ) => each.method === 'GET' ) ).toBe(
			true
		);
		unmount();
	} );

	it( 'offers no version actions before the first publish', async () => {
		const { container, unmount } = await render(
			<FlowEditor
				client={ fakeClient( {
					'GET flows/7': {
						...flowSummary(),
						definition: LIVE,
						definition_source: 'draft',
						issues: [],
					},
				} ) }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		expect(
			button( container, 'Status: Draft, never published' )
		).not.toBeNull();
		expect( button( container, 'More actions' ) ).toBeNull();
		expect( button( container, 'Sending' )?.disabled ).toBe( true );
		expect( button( container, 'Publish' )?.disabled ).toBe( false );
		unmount();
	} );
} );
