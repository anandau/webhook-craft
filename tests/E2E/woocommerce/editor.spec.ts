/**
 * The pilot in the editor (4C criteria 4 and 5; ARCHITECTURE.md §17.3 item 2). An
 * administrator builds the nested §16 A order payload with lists built from each item, a join
 * and a chain of converters, and the preview equals the fixture without writing a delivery.
 * The status trigger's from and to selectors are editable. Every plugin screen, tab, dialog
 * and panel the tests open passes the axe scan (D49): the flow list, the Add flow dialog, the
 * Trigger, Payload and Destination tabs and the Preview panel.
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import type { Locator, Page } from '@playwright/test';

import { app, expectAccessible, open } from '../support';
import { expectedPayload } from './site';

const SAMPLE = 'Sample order #1042, cash on delivery (synthetic)';

async function deliveryCount( requestUtils: RequestUtils ): Promise< number > {
	const page = await requestUtils.rest< { total: number } >( {
		path: '/webhook-craft/v1/deliveries',
		params: { per_page: 1, kind: 'all' },
	} );
	return page.total;
}

/**
 * Creates an empty flow from the list (the add-flow wizard's "Save as draft and exit", before
 * any step) and names it in the editor; the name is saved with the next draft.
 *
 * @param page Page.
 * @param name Flow name.
 */
async function createFlow( page: Page, name: string ): Promise< void > {
	await open( page );
	// The flow list, with the seeded pilot flow and the flows earlier tests made.
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Add flow', exact: true } ).click();
	await expect(
		page.getByRole( 'heading', { name: 'What should start this flow?' } )
	).toBeVisible();
	await expectAccessible( page );
	await page
		.getByRole( 'button', { name: 'Save as draft and exit' } )
		.click();
	const title = page.getByLabel( 'Flow name' );
	await expect( title ).toHaveValue( 'New flow' );
	await title.fill( name );
}

async function chooseTrigger( page: Page, id: string ): Promise< void > {
	await page.getByRole( 'tab', { name: /^Trigger/ } ).click();
	await page
		.getByRole( 'button', { name: /^(Choose a trigger|Change trigger)…$/ } )
		.click();
	const picker = page.getByRole( 'dialog', {
		name: /^(Choose a trigger|Change trigger)$/,
	} );
	await picker.locator( `[data-trigger-id="${ id }"]` ).click();
	await expect( picker ).toBeHidden();
}

async function setDestination( page: Page ): Promise< void > {
	await page.getByRole( 'tab', { name: /^Destination/ } ).click();
	await page
		.getByLabel( 'Send to (HTTPS address)' )
		.fill( 'https://example.com/webhook' );
	await expectAccessible( page );
}

async function saveDraft( page: Page ): Promise< void > {
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect( app( page ).getByText( 'Draft saved.' ) ).toBeVisible();
}

/**
 * A part of the payload, by the name its builder shows: an entry's key, or a part such as
 * "Source list".
 *
 * @param scope Where to look.
 * @param name  Name.
 */
function part( scope: Locator, name: string ): Locator {
	return scope.getByRole( 'group', { name, exact: true } );
}

/**
 * The transformers of a part itself, not of the parts inside it.
 *
 * @param node The part.
 */
function chain( node: Locator ): Locator {
	// The node's own chain, beside its missing-value policy; not a nested node's.
	return node.locator(
		':scope > .webhook-craft-node-extras > .webhook-craft-transforms'
	);
}

async function addTransformer( node: Locator, id: string ): Promise< void > {
	await chain( node )
		.getByRole( 'button', { name: '+ Add a step', exact: true } )
		.click();
	await chain( node ).locator( `[data-transformer-id="${ id }"]` ).click();
}

/**
 * Adds a payload field and opens it in its drawer, with its key filled in.
 *
 * @param page  Page.
 * @param index The field's position, counted from 1.
 * @param key   Its key.
 * @return The field's part, inside the drawer.
 */
async function addField(
	page: Page,
	index: number,
	key: string
): Promise< Locator > {
	await part( app( page ), 'Payload' )
		.getByRole( 'button', { name: '+ Add field', exact: true } )
		.click();
	const drawer = page.locator( '.webhook-craft-drawer' );
	await drawer
		.getByLabel( `Key of entry ${ index }`, { exact: true } )
		.fill( key );

	return part( drawer, key );
}

async function closeField( page: Page ): Promise< void > {
	const drawer = page.locator( '.webhook-craft-drawer' );
	await drawer.getByRole( 'button', { name: 'Done', exact: true } ).click();
	await expect( drawer ).toBeHidden();
}

async function pickField(
	node: Locator,
	label: string,
	ref: string
): Promise< void > {
	await node
		.getByLabel( `${ label }: field`, { exact: true } )
		.selectOption( ref );
}

/**
 * Makes a part a list built from each order item.
 *
 * @param node The part.
 * @param key  Its key.
 */
async function mapItems( node: Locator, key: string ): Promise< Locator > {
	await node
		.getByLabel( `${ key }: source`, { exact: true } )
		.selectOption( 'map' );
	await pickField(
		part( node, 'Source list' ),
		'Source list',
		'order.items'
	);
	return part( node, 'Each item becomes' );
}

test( 'builds the pilot payload with item lists, a join and converters, and previews it without sending', async ( {
	page,
	requestUtils,
} ) => {
	const before = await deliveryCount( requestUtils );
	await createFlow( page, 'Pilot built in the browser' );
	await chooseTrigger( page, 'wc.order.submitted' );
	await expectAccessible( page );

	await page.getByRole( 'tab', { name: /^Payload/ } ).click();
	// Each field is added and set up in its drawer.
	const number = await addField( page, 1, 'order_number' );
	await pickField( number, 'order_number', 'order.number' );
	await closeField( page );

	const name = await addField( page, 2, 'customer_name' );
	await pickField( name, 'customer_name', 'order.billing.full_name' );
	await addTransformer( name, 'text.trim' );
	await addTransformer( name, 'text.default' );
	// Any-value options use the typed value input (UX-19); text is the starting type.
	await name.getByLabel( 'value', { exact: true } ).fill( 'Customer' );
	await expectAccessible( page );
	await closeField( page );

	const phone = await addField( page, 3, 'phone' );
	await pickField( phone, 'phone', 'order.billing.phone' );
	await addTransformer( phone, 'phone.normalize' );
	await phone.getByLabel( 'region', { exact: true } ).fill( 'IN' );
	await phone.getByLabel( 'format', { exact: true } ).selectOption( 'E164' );
	// The drawer previews the field on the sample order, step by step.
	await expect(
		chain( phone ).locator( '.webhook-craft-step-result' )
	).toContainText( 'On the sample:' );
	await closeField( page );

	await pickField(
		await addField( page, 4, 'total' ),
		'total',
		'order.total'
	);
	await closeField( page );
	await pickField(
		await addField( page, 5, 'currency' ),
		'currency',
		'order.currency'
	);
	await closeField( page );

	// Each item becomes an object of its name and quantity.
	const item = await mapItems( await addField( page, 6, 'items' ), 'items' );
	await item
		.getByLabel( 'Each item becomes: source', { exact: true } )
		.selectOption( 'object' );
	for ( const [ index, key ] of [ 'name', 'qty' ].entries() ) {
		await item
			.getByRole( 'button', { name: 'Add entry', exact: true } )
			.click();
		await item
			.getByLabel( `Key of entry ${ index + 1 }`, { exact: true } )
			.fill( key );
	}
	await pickField( part( item, 'name' ), 'name', 'item.name' );
	await pickField( part( item, 'qty' ), 'qty', 'item.quantity' );
	await closeField( page );

	// Each item becomes a line of text, and the lines are joined.
	const summary = await addField( page, 7, 'product_summary' );
	const line = await mapItems( summary, 'product_summary' );
	await line
		.getByLabel( 'Each item becomes: source', { exact: true } )
		.selectOption( 'template' );
	await line
		.getByLabel( 'Each item becomes: text', { exact: true } )
		.fill( '{{item.name}} × {{item.quantity}}' );
	await addTransformer( summary, 'collection.join' );
	await chain( summary )
		.getByLabel( 'separator', { exact: true } )
		.fill( '\n' );
	await closeField( page );
	await expectAccessible( page );

	await setDestination( page );
	await saveDraft( page );
	await expect(
		page.getByRole( 'button', { name: 'Publish', exact: true } )
	).toBeEnabled();

	await page.getByRole( 'button', { name: 'Preview', exact: true } ).click();
	const panel = page.getByRole( 'complementary', { name: 'Preview' } );
	await panel.getByLabel( 'Sample' ).selectOption( { label: SAMPLE } );
	await panel.getByRole( 'button', { name: 'Run preview' } ).click();
	const shown = panel.locator( 'h3:text-is("Payload") + pre' );
	await expect( shown ).toBeVisible();
	expect( JSON.parse( ( await shown.textContent() ) ?? '' ) ).toEqual(
		expectedPayload( '1042' )
	);
	await expectAccessible( page );

	expect( await deliveryCount( requestUtils ) ).toBe( before );
} );

test( 'edits the status trigger’s from and to selectors, which decide whether a sample matches', async ( {
	page,
	requestUtils,
} ) => {
	const before = await deliveryCount( requestUtils );
	await createFlow( page, 'Status selectors' );
	await chooseTrigger( page, 'wc.order.status_changed' );

	const from = page.getByLabel( 'From statuses', { exact: true } );
	await from.fill( 'pending' );
	await from.press( 'Enter' );
	const to = page.getByLabel( 'To statuses', { exact: true } );
	await to.fill( 'completed' );
	await to.press( 'Enter' );
	await expect(
		app( page ).getByText( /^Old statuses that fire/ )
	).toBeVisible();
	await expectAccessible( page );

	await setDestination( page );
	await saveDraft( page );

	// The saved selectors come back after a reload.
	await page.reload();
	await expect( page.getByLabel( 'Flow name' ) ).toHaveValue(
		'Status selectors'
	);
	await page.getByRole( 'tab', { name: /^Trigger/ } ).click();
	const tokens = app( page ).locator(
		'.components-form-token-field__token-text'
	);
	await expect( tokens.filter( { hasText: 'pending' } ) ).toHaveCount( 1 );
	await expect( tokens.filter( { hasText: 'completed' } ) ).toHaveCount( 1 );

	// The sample order moves from pending to processing, which the selectors leave out.
	await page.getByRole( 'button', { name: 'Preview', exact: true } ).click();
	const panel = page.getByRole( 'complementary', { name: 'Preview' } );
	await panel.getByLabel( 'Sample' ).selectOption( { label: SAMPLE } );
	await panel.getByRole( 'button', { name: 'Run preview' } ).click();
	await expect( panel ).toContainText(
		"That sample does not match the trigger's options."
	);
	await expectAccessible( page );

	expect( await deliveryCount( requestUtils ) ).toBe( before );
} );
