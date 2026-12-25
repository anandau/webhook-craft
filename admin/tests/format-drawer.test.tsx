/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { act } from 'react';

/**
 * Internal dependencies
 */
import { getCatalog, parsePreview } from '../src/api/flows';
import type { Catalog, PreviewResult } from '../src/api/flows';
import { PayloadBuilder } from '../src/editor/builders';
import { rootScope } from '../src/editor/scope';
import { SamplePreviewContext } from '../src/editor/stepValues';
import type { SamplePreview } from '../src/editor/stepValues';
import { JsonObject, parseJson, stringifyJson } from '../src/json/strict';
import type { JsonValue } from '../src/json/strict';
import { builderCatalog } from './builder-catalog';
import { button, click, deferred, fakeClient, named, render } from './support';

let catalog: Catalog;

beforeAll( async () => {
	// A conversion to text, so a step that needs text can be fixed.
	const transformers = [
		...builderCatalog.transformers,
		{
			id: 'type.string',
			label: 'Convert to text',
			description: '',
			category: 'type',
			accepted_types: [ 'integer', 'decimal', 'boolean', 'string' ],
			output_types: [ 'string' ],
			options_schema: { type: 'object', properties: {} },
			accepts_missing: false,
			examples: [ { input: 4, output: '4' } ],
			version: 1,
			returns_missing: false,
		},
	];
	catalog = await getCatalog(
		fakeClient( { 'GET catalog': { ...builderCatalog, transformers } } )
	);
} );

function Harness( { initial, run }: { initial: string; run: SamplePreview } ) {
	const [ value, setValue ] = useState< JsonValue >( () =>
		parseJson( initial )
	);

	return (
		<SamplePreviewContext.Provider value={ run }>
			<PayloadBuilder
				value={ value }
				onChange={ setValue }
				catalog={ catalog }
				scope={ rootScope( catalog, 'wp.post.published' ) }
			/>
			<output>{ stringifyJson( value ) }</output>
		</SamplePreviewContext.Provider>
	);
}

/** Lets the drawer's delayed sample preview run and settle. */
async function settle(): Promise< void > {
	await act( async () => {
		await new Promise( ( resolve ) => setTimeout( resolve, 450 ) );
	} );
	await act( async () => {
		await Promise.resolve();
	} );
}

function drawerText(): string {
	return (
		document.body.querySelector( '.webhook-craft-drawer' )?.textContent ??
		''
	);
}

/** The edited field previewed alone, as the server answers for made-up sample data. */
const sampled: PreviewResult = parsePreview( {
	valid: true,
	matched: true,
	payload_json: '{"value":"ASHA"}',
	request: null,
	redacted: false,
	trace: [
		{
			pointer: '/payload/entries/0/value/transforms/0',
			step: 'transform.applied',
			attributes: {
				id: 'text.upper',
				type: 'string',
				sensitivity: 'personal',
				preview: 'ASHA.RAO@EXAMPLE.COM',
			},
		},
		{
			pointer: '/payload/entries/0/value/transforms/1',
			step: 'transform.applied',
			attributes: {
				id: 'text.truncate',
				type: 'string',
				sensitivity: 'personal',
				preview: 'ASHA',
			},
		},
		{
			pointer: '/payload/entries/0/value',
			step: 'node.evaluated',
			attributes: {
				kind: 'field',
				type: 'string',
				sensitivity: 'personal',
				preview: 'ASHA',
			},
		},
	],
	trace_truncated: false,
	warnings: [],
	errors: [],
} );

describe( 'payload field drawer', () => {
	it( 'previews the edited field alone on sample data and shows each step’s result', async () => {
		const payloads: string[] = [];
		const run: SamplePreview = ( payload: JsonObject ) => {
			payloads.push( stringifyJson( payload ) );
			return Promise.resolve( sampled );
		};
		const { container, unmount } = await render(
			<Harness
				run={ run }
				initial='{"kind":"object","entries":[{"key":"id","value":{"kind":"field","ref":"post.id"}},{"key":"email","value":{"kind":"field","ref":"post.author_email","transforms":[{"id":"text.upper","options":{}},{"id":"text.truncate","options":{"length":4}}]}}]}'
			/>
		);
		// Cards name each step; the drawer opens on Edit.
		expect( container.textContent ).toContain( '→ Uppercase → Truncate' );
		await click( button( container, 'Edit email' ) );
		expect( drawerText() ).toContain( 'Previewing with sample data…' );
		await settle();

		// Only the edited field is previewed, as the payload's one entry.
		expect( payloads ).toEqual( [
			'{"kind":"object","entries":[{"key":"value","value":{"kind":"field","ref":"post.author_email","transforms":[{"id":"text.upper","options":{}},{"id":"text.truncate","options":{"length":4}}]}}]}',
		] );
		const steps = document.body.querySelectorAll(
			'.webhook-craft-drawer .webhook-craft-transform-list > li'
		);
		expect( steps[ 0 ]?.textContent ).toContain(
			'On the sample: text "ASHA.RAO@EXAMPLE.COM"'
		);
		expect( steps[ 1 ]?.textContent ).toContain(
			'On the sample: text "ASHA"'
		);
		expect(
			document.body.querySelector( '.webhook-craft-sent-as' )?.textContent
		).toBe( 'Sent astext "ASHA"' );
		unmount();
	} );

	it( 'marks a step that cannot take its input, offers the conversion, and previews up to it', async () => {
		const payloads: string[] = [];
		const run: SamplePreview = ( payload: JsonObject ) => {
			payloads.push( stringifyJson( payload ) );
			return Promise.resolve( sampled );
		};
		const { container, unmount } = await render(
			<Harness
				run={ run }
				initial='{"kind":"object","entries":[{"key":"code","value":{"kind":"field","ref":"post.id","transforms":[{"id":"text.upper","options":{}}]}}]}'
			/>
		);
		expect( container.textContent ).toContain(
			'Not sent: fix its formatting'
		);
		await click( button( container, 'Edit code' ) );
		await settle();
		expect( drawerText() ).toContain(
			'Uppercase needs string, but the value here is integer. This field is not sent until this is fixed.'
		);
		expect( drawerText() ).toContain(
			'Not sent: a formatting step cannot take the value it is given.'
		);
		// The step that does not fit is left out of the sample preview.
		expect( payloads ).toEqual( [
			'{"kind":"object","entries":[{"key":"value","value":{"kind":"field","ref":"post.id"}}]}',
		] );

		await click(
			button( document.body, 'Insert “Convert to text” before this step' )
		);
		expect( document.body.querySelector( 'output' )?.textContent ).toBe(
			'{"kind":"object","entries":[{"key":"code","value":{"kind":"field","ref":"post.id","transforms":[{"id":"type.string","options":{}},{"id":"text.upper","options":{}}]}}]}'
		);
		expect( drawerText() ).not.toContain( 'needs string' );
		expect( container.textContent ).not.toContain(
			'Not sent: fix its formatting'
		);
		unmount();
	} );

	it( 'shows no step result from a preview of other inputs, even one that answers late', async () => {
		const answers: Array< ReturnType< typeof deferred< PreviewResult > > > =
			[];
		const run: SamplePreview = () => {
			const answer = deferred< PreviewResult >();
			answers.push( answer );
			return answer.promise;
		};
		const { container, unmount } = await render(
			<Harness
				run={ run }
				initial='{"kind":"object","entries":[{"key":"email","value":{"kind":"field","ref":"post.author_email","transforms":[{"id":"text.upper","options":{}},{"id":"text.truncate","options":{"length":4}}]}}]}'
			/>
		);
		const results = () =>
			Array.from(
				document.body.querySelectorAll(
					'.webhook-craft-drawer .webhook-craft-step-result'
				)
			).map( ( element ) => element.textContent );
		await click( button( container, 'Edit email' ) );
		await settle();
		answers[ 0 ]?.resolve( sampled );
		await settle();
		expect( results() ).toEqual( [
			'On the sample: text "ASHA.RAO@EXAMPLE.COM"',
			'On the sample: text "ASHA"',
		] );

		// Removing the first step: its old result is not shown under Truncate.
		await click( named( document.body, 'Remove step 1' ) );
		expect( results() ).toEqual( [] );
		expect( drawerText() ).toContain( 'Previewing with sample data…' );

		// The other step removed before that preview answers: its late answer is dropped.
		await settle();
		expect( answers ).toHaveLength( 2 );
		await click( named( document.body, 'Remove step 1' ) );
		answers[ 1 ]?.resolve( sampled );
		await settle();
		expect( results() ).toEqual( [] );
		expect( answers ).toHaveLength( 3 );
		answers[ 2 ]?.resolve(
			parsePreview( {
				valid: true,
				matched: true,
				payload_json: null,
				request: null,
				redacted: false,
				trace: [
					{
						pointer: '/payload/entries/0/value',
						step: 'node.evaluated',
						attributes: {
							kind: 'field',
							type: 'string',
							sensitivity: 'personal',
							preview: 'asha.rao@example.com',
						},
					},
				],
				trace_truncated: false,
				warnings: [],
				errors: [],
			} )
		);
		await settle();
		expect(
			document.body.querySelector( '.webhook-craft-sent-as' )?.textContent
		).toBe( 'Sent astext "asha.rao@example.com"' );
		unmount();
	} );

	it( 'shows the results of the steps before one that does not fit', async () => {
		const run: SamplePreview = () =>
			Promise.resolve(
				parsePreview( {
					valid: true,
					matched: true,
					payload_json: null,
					request: null,
					redacted: false,
					trace: [
						{
							pointer: '/payload/entries/0/value/transforms/0',
							step: 'transform.applied',
							attributes: {
								id: 'type.integer',
								type: 'integer',
								sensitivity: 'standard',
								preview: '5',
							},
						},
					],
					trace_truncated: false,
					warnings: [],
					errors: [],
				} )
			);
		const { container, unmount } = await render(
			<Harness
				run={ run }
				initial='{"kind":"object","entries":[{"key":"n","value":{"kind":"field","ref":"post.title","transforms":[{"id":"type.integer","options":{}},{"id":"text.upper","options":{}}]}}]}'
			/>
		);
		await click( button( container, 'Edit n' ) );
		await settle();
		const steps = document.body.querySelectorAll(
			'.webhook-craft-drawer .webhook-craft-transform-list > li'
		);
		expect( steps[ 0 ]?.textContent ).toContain(
			'On the sample: whole number 5'
		);
		expect( steps[ 1 ]?.textContent ).toContain(
			'Uppercase needs string, but the value here is integer.'
		);
		expect( steps[ 1 ]?.textContent ).not.toContain( 'On the sample' );
		unmount();
	} );

	it( 'says so when the trigger has no sample data', async () => {
		const { container, unmount } = await render(
			<Harness
				run={ null }
				initial='{"kind":"object","entries":[{"key":"id","value":{"kind":"field","ref":"post.id"}}]}'
			/>
		);
		await click( button( container, 'Edit id' ) );
		expect( drawerText() ).toContain(
			'This trigger has no sample data to preview with.'
		);
		expect( drawerText() ).toContain(
			'No formatting: the value is sent as it is.'
		);
		unmount();
	} );
} );
