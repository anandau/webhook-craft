import { ApiError } from '../src/api/client';
import { getCatalog, parseFlowDetail, parsePreview } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { ConditionsBuilder, PayloadBuilder } from '../src/editor/builders';
import { rootScope } from '../src/editor/scope';
import {
	PreviewMarksContext,
	pointerOf,
	previewMarks,
	stepLabel,
	valueLabel,
} from '../src/editor/trace';
import { parseJson } from '../src/json/strict';
import { PreviewPanel } from '../src/screens/PreviewPanel';
import { builderCatalog } from './builder-catalog';
import {
	button,
	choose,
	click,
	fakeClient,
	flowSummary,
	flush,
	render,
} from './support';

let catalog: Catalog;

beforeAll( async () => {
	catalog = await getCatalog(
		fakeClient( { 'GET catalog': builderCatalog } )
	);
} );

describe( 'trace in words', () => {
	it( 'maps builder paths to definition pointers', () => {
		expect( pointerOf( 'payload/tree' ) ).toBe( '/payload' );
		expect( pointerOf( 'payload/tree/entries/0/value' ) ).toBe(
			'/payload/entries/0/value'
		);
		expect( pointerOf( 'conditions/tree/children/1' ) ).toBe(
			'/conditions/children/1'
		);
	} );

	it( 'describes values by what the server allowed, and nothing more', () => {
		expect(
			valueLabel( {
				type: 'string',
				sensitivity: 'standard',
				preview: 'Hello',
			} )
		).toBe( 'text "Hello"' );
		expect(
			valueLabel( {
				type: 'integer',
				sensitivity: 'standard',
				preview: '7',
			} )
		).toBe( 'whole number 7' );
		expect(
			valueLabel( {
				type: 'string',
				sensitivity: 'personal',
				redacted: true,
			} )
		).toBe( 'text (value hidden: personal or secret data)' );
		expect(
			valueLabel( { type: 'array', sensitivity: 'standard', count: 3 } )
		).toBe( 'list with 3 items' );
	} );

	it( 'describes each step, per item inside a list', () => {
		expect(
			stepLabel( {
				pointer: '/payload/transforms/0',
				step: 'transform.applied',
				attributes: { id: 'text.upper', type: 'string', index: 1 },
			} )
		).toBe( 'Item 2: text.upper gave text' );
		expect(
			stepLabel( {
				pointer: '/conditions/children/0',
				step: 'condition.rule',
				attributes: {
					operator: 'exists',
					result: false,
					missing: 'left',
				},
			} )
		).toBe( 'Rule exists: no (the left side was missing)' );
		expect(
			stepLabel( {
				pointer: '/conditions/children/2',
				step: 'condition.skipped',
				attributes: {},
			} )
		).toBe( 'Not checked: the group was already decided' );
	} );
} );

const failing = parsePreview( {
	valid: false,
	matched: true,
	payload_json: null,
	request: null,
	redacted: false,
	trace: [
		{
			pointer: '/payload/entries/0/value',
			step: 'field.resolved',
			attributes: { kind: 'field', missing: false },
		},
		{
			pointer: '/payload/entries/0/value/transforms/0',
			step: 'transform.applied',
			attributes: {
				id: 'text.upper',
				type: 'string',
				sensitivity: 'standard',
			},
		},
		{
			pointer: '/payload/entries/1/value',
			step: 'node.evaluated',
			attributes: {
				kind: 'field',
				type: 'string',
				sensitivity: 'personal',
				redacted: true,
			},
		},
	],
	trace_truncated: false,
	warnings: [],
	errors: [
		{
			code: 'webhook_craft_transform_failed',
			pointer: '/payload/entries/0/value/transforms/1',
		},
	],
} );

describe( 'preview marks on the builder rows', () => {
	it( 'shows each step’s result type and marks the step that failed', async () => {
		const payload = parseJson(
			JSON.stringify( {
				kind: 'object',
				entries: [
					{
						key: 'title',
						value: {
							kind: 'field',
							ref: 'post.title',
							transforms: [
								{ id: 'text.upper', options: {} },
								{ id: 'text.truncate', options: { length: 5 } },
							],
						},
					},
					{
						key: 'email',
						value: { kind: 'field', ref: 'post.author_email' },
					},
				],
			} )
		);
		const { container, unmount } = await render(
			<PreviewMarksContext.Provider value={ previewMarks( failing ) }>
				<PayloadBuilder
					value={ payload }
					onChange={ () => {} }
					catalog={ catalog }
					scope={ rootScope( catalog, 'wp.post.published' ) }
				/>
			</PreviewMarksContext.Provider>
		);

		// Both fields stay cards; the one holding the failed step says it needs attention.
		expect(
			container.querySelectorAll( '.webhook-craft-entry.is-folded' )
		).toHaveLength( 2 );
		expect(
			container.querySelector( '.webhook-craft-badge.is-error' )
				?.textContent
		).toBe( 'Needs attention' );
		await click( button( container, 'Edit title' ) );

		const page = document.body;
		const steps = page.querySelectorAll(
			'.webhook-craft-drawer .webhook-craft-transform-list > li'
		);
		expect( steps[ 0 ]?.textContent ).toContain(
			'Last preview: text.upper gave text'
		);
		expect( steps[ 1 ]?.textContent ).toContain(
			'Preview failed here: webhook_craft_transform_failed'
		);
		expect( steps[ 0 ]?.textContent ).not.toContain( 'failed here' );
		await click( button( page, 'Done' ) );
		await click( button( container, 'Edit email' ) );
		expect(
			page.querySelector( '.webhook-craft-drawer' )?.textContent
		).toContain(
			'Last preview: Result: text (value hidden: personal or secret data)'
		);
		unmount();
	} );

	it( 'shows nothing without a preview', async () => {
		const { container, unmount } = await render(
			<ConditionsBuilder
				value={ null }
				onChange={ () => {} }
				catalog={ catalog }
				scope={ rootScope( catalog, 'wp.post.published' ) }
			/>
		);
		expect(
			container.querySelector( '.webhook-craft-preview-note' )
		).toBeNull();
		unmount();
	} );
} );

const samples = {
	items: [
		{
			kind: 'synthetic',
			id: 'synthetic.post.basic',
			label: 'Sample post (synthetic)',
		},
		{ kind: 'record', type: 'post', id: 12, label: 'Hello world' },
	],
};

const publishedRaw = {
	...flowSummary( {
		active_revision: {
			id: 30,
			revision_no: 2,
			trigger_id: 'wp.post.published',
			created_at: '2026-12-19T10:00:00Z',
		},
	} ),
	definition: '{}',
	definition_source: 'draft',
	issues: [],
	destination_host: 'hooks.example.com',
};
const published = parseFlowDetail( publishedRaw );

describe( 'preview panel steps and test sends', () => {
	it( 'lists the evaluation steps and tells the editor, then clears the marks on close', async () => {
		const results: Array< unknown > = [];
		const client = fakeClient( {
			'GET samples': samples,
			'POST preview': {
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
				trace_truncated: true,
				warnings: [],
				errors: [],
			},
		} );
		const { container, unmount } = await render(
			<PreviewPanel
				client={ client }
				flow={ published }
				triggerId="wp.post.published"
				unsaved={ null }
				onResult={ ( result ) => results.push( result ) }
				onClose={ () => {} }
			/>
		);
		await flush();
		await click( button( container, 'Run preview' ) );

		expect( container.textContent ).toContain( 'Evaluation steps (1)' );
		expect( container.textContent ).toContain(
			'/conditions Conditions did not pass'
		);
		expect( container.textContent ).toContain(
			'Later steps were not recorded'
		);
		expect( results[ results.length - 1 ] ).not.toBeNull();
		unmount();
		expect( results[ results.length - 1 ] ).toBeNull();
	} );

	it( 'sends a test of the published revision only after a confirmation naming the destination', async () => {
		const client = fakeClient( {
			'GET samples': samples,
			'GET flows/7': publishedRaw,
			'POST test-deliveries': {
				id: 77,
				status: 'queued',
				is_test: true,
				parent_id: null,
			},
		} );
		const { container, unmount } = await render(
			<PreviewPanel
				client={ client }
				flow={ published }
				triggerId="wp.post.published"
				unsaved="{}"
				canSendTests
				canViewLogs
				onClose={ () => {} }
			/>
		);
		await flush();
		expect( container.textContent ).toContain(
			'Sends one real request with published revision 2'
		);

		await click( button( container, 'Send test…' ) );
		expect( document.body.textContent ).toContain(
			'This sends a real request to hooks.example.com, built by published revision 2 from the sample "Sample post (synthetic)".'
		);
		await click( button( document.body, 'Cancel' ) );
		expect(
			client.sent.some( ( sent ) => sent.path === 'test-deliveries' )
		).toBe( false );

		await click( button( container, 'Send test…' ) );
		await click( button( document.body, 'Send test' ) );
		expect(
			client.sent.find( ( sent ) => sent.path === 'test-deliveries' )
				?.body
		).toEqual( {
			confirm: true,
			flow_id: 7,
			revision_id: 30,
			sample: { synthetic: 'synthetic.post.basic' },
		} );
		expect( container.textContent ).toContain(
			'Test queued as delivery #77.'
		);
		expect( container.textContent ).toContain( 'queued is not delivered' );
		expect( button( container, 'Open the delivery' ) ).not.toBeNull();
		unmount();
	} );

	it( 'confirms what is published when the dialog opens, and a later publication is refused, not sent', async () => {
		let answer: unknown = {
			...publishedRaw,
			active_revision: {
				id: 31,
				revision_no: 3,
				trigger_id: 'wp.post.published',
				created_at: '2026-12-19T11:00:00Z',
			},
			destination_host: 'other.example.net',
		};
		const client = fakeClient( {
			'GET samples': samples,
			'GET flows/7': () => answer,
			'POST test-deliveries': new ApiError(
				'webhook_craft_revision_changed',
				409
			),
		} );
		// The editor still shows revision 2 at hooks.example.com.
		const { container, unmount } = await render(
			<PreviewPanel
				client={ client }
				flow={ published }
				triggerId="wp.post.published"
				unsaved={ null }
				canSendTests
				onClose={ () => {} }
			/>
		);
		await flush();

		await click( button( container, 'Send test…' ) );
		expect( document.body.textContent ).toContain(
			'This sends a real request to other.example.net, built by published revision 3'
		);
		await click( button( document.body, 'Send test' ) );
		expect(
			client.sent.find( ( sent ) => sent.path === 'test-deliveries' )
				?.body
		).toMatchObject( { revision_id: 31 } );
		expect( container.textContent ).toContain(
			'Another revision was published since you confirmed. Nothing was sent.'
		);
		expect( container.textContent ).not.toContain( 'Test queued' );

		// Without a known destination the test cannot be confirmed.
		answer = { ...publishedRaw, destination_host: null };
		await click( button( container, 'Send test…' ) );
		expect( document.body.textContent ).toContain(
			'The published destination could not be read'
		);
		expect(
			button( document.body, 'Send test' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );
		await click( button( document.body, 'Cancel' ) );
		unmount();
	} );

	it( 'warns before a test with a real record, and offers no test before publishing or without the capability', async () => {
		const client = fakeClient( {
			'GET samples': samples,
			'GET flows/7': publishedRaw,
		} );
		const first = await render(
			<PreviewPanel
				client={ client }
				flow={ published }
				triggerId="wp.post.published"
				unsaved={ null }
				canSendTests
				onClose={ () => {} }
			/>
		);
		await flush();
		const sample = first.container.querySelector( 'select' );
		await choose( sample, 'record:12' );
		await click( button( first.container, 'Send test…' ) );
		expect( document.body.textContent ).toContain(
			'This sample is a real record from this site'
		);
		await click( button( document.body, 'Cancel' ) );
		first.unmount();

		const unpublished = parseFlowDetail( {
			...flowSummary(),
			definition: '{}',
			definition_source: 'draft',
			issues: [],
		} );
		const second = await render(
			<PreviewPanel
				client={ client }
				flow={ unpublished }
				triggerId="wp.post.published"
				unsaved={ null }
				canSendTests
				onClose={ () => {} }
			/>
		);
		await flush();
		expect(
			button( second.container, 'Send test…' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );
		expect( second.container.textContent ).toContain(
			'Publish the flow to send a test.'
		);
		second.unmount();

		const third = await render(
			<PreviewPanel
				client={ client }
				flow={ published }
				triggerId="wp.post.published"
				unsaved={ null }
				onClose={ () => {} }
			/>
		);
		await flush();
		expect( button( third.container, 'Send test…' ) ).toBeNull();
		third.unmount();
	} );
} );
