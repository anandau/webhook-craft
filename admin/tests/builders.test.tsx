/**
 * WordPress dependencies
 */
import { useMemo, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { BuilderOrJson } from '../src/components/BuilderOrJson';
import { ConditionsBuilder, PayloadBuilder } from '../src/editor/builders';
import {
	DraftsContext,
	invalidKeys,
	remapDrafts,
	withDraft,
	withoutDrafts,
} from '../src/editor/drafts';
import type { Draft, Drafts } from '../src/editor/drafts';
import { rootScope } from '../src/editor/scope';
import { parseJson, stringifyJson } from '../src/json/strict';
import type { JsonValue } from '../src/json/strict';
import { builderCatalog } from './builder-catalog';
import {
	button,
	choose,
	click,
	fakeClient,
	field,
	named,
	optionValues,
	render,
	select,
	type,
} from './support';

let catalog: Catalog;

beforeAll( async () => {
	catalog = await getCatalog(
		fakeClient( { 'GET catalog': builderCatalog } )
	);
} );

interface HarnessProps {
	member: 'payload' | 'conditions';
	initial: string;
}

/**
 * The value and drafts the flow editor would hold, around one builder. The current value
 * is shown as compact JSON in `output`, and the invalid draft keys in `invalid`.
 *
 * @param props         Props.
 * @param props.member
 * @param props.initial
 */
function Harness( { member, initial }: HarnessProps ) {
	const [ value, setValue ] = useState< JsonValue >( () =>
		parseJson( initial )
	);
	const [ drafts, setDrafts ] = useState< ReadonlyMap< string, Draft > >(
		new Map()
	);
	const api = useMemo< Drafts >(
		() => ( {
			get: ( key ) => drafts.get( key ),
			set: ( key, draft ) =>
				setDrafts( ( previous ) => withDraft( previous, key, draft ) ),
			clear: ( prefix ) =>
				setDrafts( ( previous ) => withoutDrafts( previous, prefix ) ),
			remap: ( prefix, to ) =>
				setDrafts( ( previous ) =>
					remapDrafts( previous, prefix, to )
				),
			invalidUnder: ( prefix ) =>
				invalidKeys( drafts ).some(
					( key ) => key === prefix || key.startsWith( prefix + '/' )
				),
		} ),
		[ drafts ]
	);
	const scope = rootScope( catalog, 'wp.post.published' );
	const builder =
		member === 'payload' ? (
			<PayloadBuilder
				value={ value }
				onChange={ setValue }
				catalog={ catalog }
				scope={ scope }
			/>
		) : (
			<ConditionsBuilder
				value={ value }
				onChange={ setValue }
				catalog={ catalog }
				scope={ scope }
			/>
		);

	return (
		<DraftsContext.Provider value={ api }>
			<BuilderOrJson
				member={ member }
				jsonLabel="JSON"
				jsonHelp=""
				value={ value }
				onChange={ setValue }
			>
				{ builder }
			</BuilderOrJson>
			<output>{ stringifyJson( value ) }</output>
			<div id="invalid">{ invalidKeys( drafts ).join( ',' ) }</div>
		</DraftsContext.Provider>
	);
}

/**
 * Opens "Add a step" and lists the steps it offers, by ID, in the order shown.
 *
 * @param root Where the chain is.
 */
async function offeredSteps( root: HTMLElement ): Promise< string[] > {
	const open = button( root, '+ Add a step' );
	if ( open !== null ) {
		await click( open );
	}
	return Array.from( root.querySelectorAll( '[data-transformer-id]' ) ).map(
		( element ) => element.getAttribute( 'data-transformer-id' ) ?? ''
	);
}

/**
 * Adds a step through "Add a step".
 *
 * @param root Where the chain is.
 * @param id   Transformer ID.
 */
async function addStep( root: HTMLElement, id: string ): Promise< void > {
	await offeredSteps( root );
	await click( root.querySelector( `[data-transformer-id="${ id }"]` ) );
}

function output( container: HTMLElement ): string {
	return container.querySelector( 'output' )?.textContent ?? '';
}

function invalid( container: HTMLElement ): string {
	return container.querySelector( '#invalid' )?.textContent ?? '';
}

describe( 'conditions builder', () => {
	it( 'starts with no conditions and adds a rule that fits the first field', async () => {
		const { container, unmount } = await render(
			<Harness member="conditions" initial="null" />
		);
		const every = container.querySelector< HTMLInputElement >(
			'input[type="radio"][value="every"]'
		);
		const match = container.querySelector< HTMLInputElement >(
			'input[type="radio"][value="match"]'
		);
		expect( every?.checked ).toBe( true );
		expect( container.textContent ).toContain(
			'Every event of the trigger sends.'
		);

		await click( match as HTMLInputElement );
		expect( output( container ) ).toBe(
			'{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"post.title"},"operator":"equals","right":{"kind":"literal","value":""}}]}'
		);

		await type(
			field( container, 'Rule 1: compare with: value' ),
			'Hello'
		);
		expect( output( container ) ).toContain(
			'"right":{"kind":"literal","value":"Hello"}'
		);

		await click(
			container.querySelector< HTMLInputElement >(
				'input[type="radio"][value="every"]'
			) as HTMLInputElement
		);
		expect( output( container ) ).toBe( 'null' );

		// Choosing "only matching events" again brings back the rule that was there.
		await click(
			container.querySelector< HTMLInputElement >(
				'input[type="radio"][value="match"]'
			) as HTMLInputElement
		);
		expect( output( container ) ).toContain( '"value":"Hello"' );
		unmount();
	} );

	it( 'offers only the comparisons that fit the value and drops the right side for unary ones', async () => {
		const { container, unmount } = await render(
			<Harness
				member="conditions"
				initial='{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"post.id"},"operator":"equals","right":{"kind":"literal","value":3}}]}'
			/>
		);
		const comparison = () => select( container, 'Rule 1: comparison' );
		expect( optionValues( comparison() ) ).toEqual( [
			'equals',
			'greater_than',
			'in',
			'exists',
		] );

		await choose( comparison(), 'exists' );
		expect( output( container ) ).toBe(
			'{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"post.id"},"operator":"exists"}]}'
		);
		expect( container.textContent ).not.toContain( 'compare with' );

		// "is one of" compares with a list.
		await choose( comparison(), 'in' );
		expect( output( container ) ).toContain(
			'"operator":"in","right":{"kind":"literal","value":[]}'
		);
		expect( container.textContent ).toContain( 'Expects a list of values' );

		// A nullable string field offers the operators for null as well.
		await choose(
			select( container, 'Rule 1: value to check: field' ),
			'post.excerpt'
		);
		expect( optionValues( comparison() ) ).toEqual( [
			'equals',
			'starts_with',
			'in',
			'exists',
			'is_null',
		] );
		unmount();
	} );

	it( 'nests groups and reorders and removes rules with buttons', async () => {
		const { container, unmount } = await render(
			<Harness
				member="conditions"
				initial='{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"post.title"},"operator":"exists"}]}'
			/>
		);
		await choose( select( container, 'Send only when: match' ), 'any' );
		await click( button( container, 'Add group to send only when' ) );
		expect( container.textContent ).toContain(
			'Add at least one rule or group: an empty group cannot be published.'
		);
		await click( button( container, 'Add rule to group 2' ) );
		expect( output( container ) ).toBe(
			'{"kind":"group","mode":"any","children":[{"kind":"rule","left":{"kind":"field","ref":"post.title"},"operator":"exists"},{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"post.title"},"operator":"equals","right":{"kind":"literal","value":""}}]}]}'
		);

		expect(
			named( container, 'Move rule 1 up' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );
		await click( named( container, 'Move group 2 up' ) );
		expect( output( container ) ).toMatch(
			/^\{"kind":"group","mode":"any","children":\[\{"kind":"group"/
		);

		await click( named( container, 'Remove group 1' ) );
		expect( output( container ) ).toBe(
			'{"kind":"group","mode":"any","children":[{"kind":"rule","left":{"kind":"field","ref":"post.title"},"operator":"exists"}]}'
		);
		unmount();
	} );
} );

describe( 'payload builder', () => {
	it( 'shows a long payload as field cards with each step by name and personal data marked', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial={
					'{"kind":"object","entries":[' +
					'{"key":"id","value":{"kind":"field","ref":"post.id"}},' +
					'{"key":"title","value":{"kind":"field","ref":"post.title","transforms":[{"id":"text.truncate","options":{"length":20}},{"id":"text.upper","options":{}}]}},' +
					'{"key":"email","value":{"kind":"field","ref":"post.author_email"}},' +
					'{"key":"source","value":{"kind":"literal","value":"blog"}}]}'
				}
			/>
		);
		const cards = Array.from(
			container.querySelectorAll( '.webhook-craft-entry.is-folded' )
		);
		expect( cards ).toHaveLength( 4 );
		expect( cards[ 1 ]?.textContent ).toContain(
			'Title (post.title) → Truncate → Uppercase'
		);
		expect( cards[ 1 ]?.textContent ).not.toContain( 'Personal data' );
		expect( cards[ 2 ]?.textContent ).toContain( 'Personal data' );
		expect( cards[ 3 ]?.textContent ).toContain( 'Fixed value "blog"' );
		expect( button( container, 'Edit title' ) ).not.toBeNull();
		unmount();
	} );

	it( 'builds an object entry by entry and reorders entries', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"object","entries":[]}'
			/>
		);
		const page = document.body;
		const drawer = () => page.querySelector( '.webhook-craft-drawer' );
		expect( container.textContent ).toContain(
			'This object has no entries yet.'
		);
		// A new field opens in the drawer; Done closes it.
		await click( button( container, '+ Add field' ) );
		expect( drawer()?.textContent ).toContain( 'Edit field entry 1' );
		await type( field( page, 'Key of entry 1' ), 'title' );
		await click( button( page, 'Done' ) );
		expect( drawer() ).toBeNull();
		await click( button( container, '+ Add field' ) );
		await type( field( page, 'Key of entry 2' ), 'id' );
		await choose( select( page, 'id: field' ), 'post.id' );
		expect( output( container ) ).toBe(
			'{"kind":"object","entries":[{"key":"title","value":{"kind":"field","ref":"post.title"}},{"key":"id","value":{"kind":"field","ref":"post.id"}}]}'
		);
		expect( drawer()?.textContent ).toContain( 'Produces integer' );
		await click( button( page, 'Done' ) );

		await click( named( container, 'Move id up' ) );
		expect( output( container ) ).toBe(
			'{"kind":"object","entries":[{"key":"id","value":{"kind":"field","ref":"post.id"}},{"key":"title","value":{"kind":"field","ref":"post.title"}}]}'
		);

		await click( button( container, 'Edit title' ) );
		await type( field( page, 'Key of entry 2' ), 'id' );
		expect( drawer()?.textContent ).toContain(
			'Another entry already uses this key.'
		);
		await click( button( page, 'Done' ) );
		await click( named( container, 'Remove id' ) );
		expect( output( container ) ).toBe(
			'{"kind":"object","entries":[{"key":"id","value":{"kind":"field","ref":"post.title"}}]}'
		);
		unmount();
	} );

	it( "picks fields by provider, with search, sensitivity and the trigger's scope", async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"field","ref":"post.author_email"}'
			/>
		);
		const picker = () => select( container, 'Payload: field' );
		const groups = Array.from(
			picker()?.querySelectorAll( 'optgroup' ) ?? []
		).map( ( group ) => group.label );
		expect( groups ).toEqual( [ 'Post', 'Site' ] );
		expect( optionValues( picker() ) ).not.toContain( 'order.total' );
		expect( container.textContent ).toContain(
			'Type: string · Personal data'
		);

		await type( field( container, 'Search: Payload: field' ), 'SITE' );
		expect( optionValues( picker() ) ).toEqual( [
			'post.author_email',
			'site.name',
		] );
		await type( field( container, 'Search: Payload: field' ), 'excerpt' );
		expect( optionValues( picker() ) ).toEqual( [
			'post.excerpt',
			'post.author_email',
		] );
		await choose( picker(), 'post.excerpt' );
		expect( output( container ) ).toBe(
			'{"kind":"field","ref":"post.excerpt"}'
		);
		expect( container.textContent ).toContain( 'Type: string or null' );
		unmount();
	} );

	it( 'keeps a field that is not available here, and says so', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"field","ref":"order.total"}'
			/>
		);
		expect(
			optionValues( select( container, 'Payload: field' ) )[ 0 ]
		).toBe( 'order.total' );
		expect( container.textContent ).toContain(
			'order.total (not available here)'
		);
		expect( output( container ) ).toBe(
			'{"kind":"field","ref":"order.total"}'
		);
		unmount();
	} );

	it( 'chains transformers that fit the type, with their options', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"field","ref":"post.title"}'
			/>
		);
		// Grouped: Text, then Convert, then Other.
		expect( await offeredSteps( container ) ).toEqual( [
			'text.upper',
			'text.truncate',
			'text.replace',
			'type.integer',
			'value.map',
		] );
		expect( container.textContent ).toContain(
			'2 more steps need a different kind of value.'
		);
		await click(
			container.querySelector( '[data-transformer-id="text.truncate"]' )
		);
		await type( field( container, 'length' ), '5' );
		await addStep( container, 'type.integer' );
		expect( output( container ) ).toBe(
			'{"kind":"field","ref":"post.title","transforms":[{"id":"text.truncate","options":{"length":5}},{"id":"type.integer","options":{}}]}'
		);
		expect( container.textContent ).toContain( 'string → integer' );
		expect( container.textContent ).toContain(
			'Produces integer (2 transformers)'
		);
		expect( await offeredSteps( container ) ).toEqual( [
			'type.integer',
			'value.map',
		] );
		// Search narrows the list by name.
		await type( field( container, 'Search steps' ), 'map' );
		expect( await offeredSteps( container ) ).toEqual( [ 'value.map' ] );

		// Options the form cannot render are edited as JSON.
		await click(
			container.querySelector( '[data-transformer-id="value.map"]' )
		);
		const json = field( container, 'Map values options (JSON)' );
		await type( json, '{"pairs":[{"from":1,"to":"one"}]}' );
		expect( output( container ) ).toContain(
			'{"id":"value.map","options":{"pairs":[{"from":1,"to":"one"}]}}'
		);

		await click( named( container, 'Remove step 1' ) );
		await click( named( container, 'Remove step 1' ) );
		await click( named( container, 'Remove step 1' ) );
		expect( output( container ) ).toBe(
			'{"kind":"field","ref":"post.title"}'
		);
		unmount();
	} );

	it( 'sets the missing-value policy, with omit only for object entries', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"object","entries":[{"key":"x","value":{"kind":"field","ref":"post.excerpt"}}]}'
			/>
		);
		// The payload's fields are cards; Edit opens the field in its drawer.
		await click( button( container, 'Edit x' ) );
		const page = document.body;
		const policies = page.querySelectorAll( 'select' );
		const labels = Array.from( page.querySelectorAll( 'label' ) )
			.map( ( label ) => label.textContent )
			.filter( ( text ) => text === 'When the value is missing' );
		expect( labels.length ).toBe( 2 );
		// The root's policy is on the page; the entry's is in the drawer, after it.
		const [ rootPolicy, entryPolicy ] = Array.from( policies ).filter(
			( element ) =>
				Array.from( element.options ).some(
					( option ) => option.value === 'default'
				)
		);
		expect( optionValues( rootPolicy ?? null ) ).toEqual( [
			'',
			'error',
			'null',
			'default',
		] );
		expect( optionValues( entryPolicy ?? null ) ).toEqual( [
			'',
			'error',
			'null',
			'omit',
			'default',
		] );

		await choose( entryPolicy ?? null, 'default' );
		expect( output( container ) ).toBe(
			'{"kind":"object","entries":[{"key":"x","value":{"kind":"field","ref":"post.excerpt","on_missing":"default","default_value":""}}]}'
		);
		await choose( select( page, 'Default value: type' ), 'number' );
		await type( field( page, 'Default value' ), '-0' );
		expect( invalid( container ) ).toBe(
			'payload/tree/entries/0/value/default_value'
		);

		// Another policy drops the default value and its draft.
		await choose( entryPolicy ?? null, 'omit' );
		expect( output( container ) ).toBe(
			'{"kind":"object","entries":[{"key":"x","value":{"kind":"field","ref":"post.excerpt","on_missing":"omit"}}]}'
		);
		expect( invalid( container ) ).toBe( '' );
		unmount();
	} );

	it( 'scopes the item and its fields to a map body', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"literal","value":"x"}'
			/>
		);
		await choose( select( container, 'Payload: source' ), 'map' );
		expect( output( container ) ).toBe(
			'{"kind":"map","source":{"kind":"field","ref":"post.lines"},"body":{"kind":"field","ref":"item"}}'
		);
		const body = select( container, 'Each item becomes: field' );
		expect( optionValues( body ).slice( 0, 4 ) ).toEqual( [
			'item',
			'index',
			'item.sku',
			'item.qty',
		] );
		expect(
			optionValues( select( container, 'Source list: field' ) )
		).not.toContain( 'item.sku' );
		await choose( body, 'item.sku' );
		expect( output( container ) ).toContain(
			'"body":{"kind":"field","ref":"item.sku"}'
		);
		unmount();
	} );

	it( 'filters a list with a condition on its items', async () => {
		const { container, unmount } = await render(
			<Harness member="payload" initial='{"kind":"array","items":[]}' />
		);
		await choose( select( container, 'Payload: source' ), 'filter' );
		await click( button( container, 'Add rule to keep the items where' ) );
		await choose(
			select( container, 'Rule 1: value to check: field' ),
			'item.qty'
		);
		await choose(
			select( container, 'Rule 1: comparison' ),
			'greater_than'
		);
		await choose(
			select( container, 'Rule 1: compare with: value: type' ),
			'number'
		);
		await type( field( container, 'Rule 1: compare with: value' ), '2' );
		expect( output( container ) ).toBe(
			'{"kind":"filter","source":{"kind":"field","ref":"post.lines"},"condition":{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"item.qty"},"operator":"greater_than","right":{"kind":"literal","value":2}}]}}'
		);
		expect( container.textContent ).toContain(
			'Expects integer, like the left side.'
		);
		unmount();
	} );

	it( 'moves the text typed in a row with the row, and forgets it with the row', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"array","items":[{"kind":"literal","value":1},{"kind":"literal","value":2}]}'
			/>
		);
		await type( field( container, 'item 2: value' ), '1.5' );
		expect( invalid( container ) ).toBe( 'payload/tree/items/1/value' );

		await click( named( container, 'Move item 2 up' ) );
		expect( invalid( container ) ).toBe( 'payload/tree/items/0/value' );
		expect( field( container, 'item 1: value' )?.value ).toBe( '1.5' );
		expect( field( container, 'item 2: value' )?.value ).toBe( '1' );
		expect( output( container ) ).toBe(
			'{"kind":"array","items":[{"kind":"literal","value":2},{"kind":"literal","value":1}]}'
		);

		await click( named( container, 'Remove item 1' ) );
		expect( invalid( container ) ).toBe( '' );
		expect( output( container ) ).toBe(
			'{"kind":"array","items":[{"kind":"literal","value":1}]}'
		);
		unmount();
	} );

	it( 'shows a part it does not understand as JSON and keeps it as written', async () => {
		const initial =
			'{"kind":"array","items":[{"kind":"mystery","b":1,"a":[1,{}]},{"kind":"literal","value":"12.50"}]}';
		const { container, unmount } = await render(
			<Harness member="payload" initial={ initial } />
		);
		expect( field( container, 'item 1 (JSON)' ) ).not.toBeNull();
		await type( field( container, 'item 2: value' ), '12.50' );
		expect( output( container ) ).toBe( initial );
		await click( button( container, 'Add item' ) );
		expect( output( container ) ).toBe(
			initial.slice( 0, -2 ) + ',{"kind":"field","ref":"post.title"}]}'
		);
		unmount();
	} );
	it( 'keeps null when the type of a fixed value is set to null', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"literal","value":"x"}'
			/>
		);
		await choose( select( container, 'Payload: value: type' ), 'null' );
		expect( output( container ) ).toBe( '{"kind":"literal","value":null}' );
		expect( select( container, 'Payload: value: type' )?.value ).toBe(
			'null'
		);
		expect( container.textContent ).toContain( 'Produces null' );

		// A default value can be null too, distinct from a missing value.
		await choose(
			select( container, 'When the value is missing' ),
			'default'
		);
		await choose( select( container, 'Default value: type' ), 'null' );
		expect( output( container ) ).toBe(
			'{"kind":"literal","value":null,"on_missing":"default","default_value":null}'
		);
		expect( select( container, 'Default value: type' )?.value ).toBe(
			'null'
		);
		unmount();
	} );

	it( 'keeps an empty replacement, which a required option allows', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial='{"kind":"field","ref":"post.title"}'
			/>
		);
		await addStep( container, 'text.replace' );
		await type( field( container, 'search' ), '-' );
		await type( field( container, 'replace' ), 'x' );
		await type( field( container, 'replace' ), '' );
		expect( output( container ) ).toBe(
			'{"kind":"field","ref":"post.title","transforms":[{"id":"text.replace","options":{"search":"-","replace":""}}]}'
		);
		expect( field( container, 'replace' )?.value ).toBe( '' );
		unmount();
	} );
	it( 'keeps line breaks in text values and templates', async () => {
		const { container, unmount } = await render(
			<Harness
				member="payload"
				initial={
					'{"kind":"array","items":[{"kind":"literal","value":"first\\nsecond"},{"kind":"template","template":"Hi\\n{{post.title}}"}]}'
				}
			/>
		);
		expect( field( container, 'item 1: value' )?.value ).toBe(
			'first\nsecond'
		);
		expect( field( container, 'item 2: text' )?.value ).toBe(
			'Hi\n{{post.title}}'
		);

		await type( field( container, 'item 1: value' ), 'one\ntwo' );
		await type( field( container, 'item 2: text' ), 'Order\n{{post.id}}' );
		expect( output( container ) ).toBe(
			'{"kind":"array","items":[{"kind":"literal","value":"one\\ntwo"},{"kind":"template","template":"Order\\n{{post.id}}"}]}'
		);
		unmount();
	} );

	it( 'keeps a line break as a join separator, and an empty one as written', async () => {
		const initial =
			'{"kind":"array","items":[{"kind":"field","ref":"post.lines","transforms":[{"id":"collection.join","options":{"separator":"\\n"}}]},{"kind":"field","ref":"post.lines","transforms":[{"id":"collection.join","options":{"separator":""}}]}]}';
		const { container, unmount } = await render(
			<Harness member="payload" initial={ initial } />
		);
		const separators = Array.from( container.querySelectorAll( 'label' ) )
			.filter( ( label ) => label.textContent?.trim() === 'separator' )
			.map( ( label ) =>
				container.ownerDocument.getElementById(
					label.getAttribute( 'for' ) ?? ''
				)
			) as HTMLTextAreaElement[];
		expect( separators.map( ( element ) => element.value ) ).toEqual( [
			'\n',
			'',
		] );
		// Showing them changes nothing: the empty separator stays written.
		expect( output( container ) ).toBe( initial );

		await type( separators[ 0 ] ?? null, ', ' );
		await type( separators[ 0 ] ?? null, '\n' );
		expect( output( container ) ).toBe( initial );

		// Clearing an optional option removes it, so its default (empty) applies.
		await type( separators[ 0 ] ?? null, '' );
		expect( output( container ) ).toContain(
			'{"kind":"field","ref":"post.lines","transforms":[{"id":"collection.join","options":{}}]}'
		);
		unmount();
	} );
} );

describe( 'builder or JSON', () => {
	it( 'refuses to switch while either side holds text that is not accepted', async () => {
		const { container, unmount } = await render(
			<Harness member="payload" initial='{"kind":"literal","value":1}' />
		);
		await type( field( container, 'Payload: value' ), 'x' );
		expect(
			button( container, 'Edit as JSON' )?.getAttribute( 'aria-disabled' )
		).toBe( 'true' );
		expect( container.textContent ).toContain(
			'Fix the highlighted fields before editing as JSON.'
		);
		await click( button( container, 'Edit as JSON' ) );
		expect( field( container, 'JSON' ) ).toBeNull();
		await type( field( container, 'Payload: value' ), '7' );
		await click( button( container, 'Edit as JSON' ) );

		const json = () => field( container, 'JSON' );
		expect( json()?.value ).toContain( '"value": 7' );
		await type( json(), '{"kind":' );
		expect(
			button( container, 'Use the visual builder' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );
		await click( button( container, 'Use the visual builder' ) );
		expect( json()?.value ).toBe( '{"kind":' );
		await type( json(), '{"kind":"literal","value":true}' );
		await click( button( container, 'Use the visual builder' ) );
		expect( select( container, 'Payload: value' )?.value ).toBe( 'true' );
		expect( output( container ) ).toBe( '{"kind":"literal","value":true}' );
		unmount();
	} );

	it( 'drops builder drafts when the JSON text replaces the tree', async () => {
		const { container, unmount } = await render(
			<Harness
				member="conditions"
				initial='{"kind":"group","mode":"all","children":[]}'
			/>
		);
		await click( button( container, 'Add rule to send only when' ) );
		await choose(
			select( container, 'Rule 1: compare with: value: type' ),
			'number'
		);
		await type( field( container, 'Rule 1: compare with: value' ), '7' );
		expect( invalid( container ) ).toBe( '' );
		await click( button( container, 'Edit as JSON' ) );
		await type( field( container, 'JSON' ), 'null' );
		await click( button( container, 'Use the visual builder' ) );
		expect(
			container.querySelector< HTMLInputElement >(
				'input[type="radio"][value="every"]'
			)?.checked
		).toBe( true );
		expect( output( container ) ).toBe( 'null' );
		unmount();
	} );
} );
