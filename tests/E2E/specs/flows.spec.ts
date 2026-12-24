/**
 * Flows: create from the list, publish only once valid, enable explicitly, and preview
 * without sending (ARCHITECTURE.md §17.3 items 1 to 3).
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import { app, expectAccessible, open, seed } from '../support';

async function deliveryCount(
	requestUtils: import( '@wordpress/e2e-test-utils-playwright' ).RequestUtils
): Promise< number > {
	const page = await requestUtils.rest< { total: number } >( {
		path: '/webhook-craft/v1/deliveries',
		params: { per_page: 1, kind: 'all' },
	} );
	return page.total;
}

test( 'creates a flow, refuses to publish it incomplete, then publishes and enables it', async ( {
	page,
} ) => {
	await open( page );
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Add flow', exact: true } ).click();
	const add = page.getByRole( 'dialog', { name: 'Add flow' } );
	await expect( add ).toBeVisible();
	await add.getByLabel( 'Name' ).fill( 'Browser flow' );
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Create' } ).click();

	await expect( page.getByLabel( 'Flow name' ) ).toHaveValue(
		'Browser flow'
	);
	await expectAccessible( page );

	// A new flow starts with no trigger chosen (UX-08); triggers are grouped by source.
	await expect( app( page ) ).toContainText( 'Choose a trigger' );
	await page
		.getByLabel( 'When this happens' )
		.selectOption( 'wp.post.published' );

	// Saved without a destination: the server lists the problem on its tab, and Publish stays
	// unavailable until the draft has none.
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect( app( page ).getByText( 'Draft saved.' ) ).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Publish', exact: true } )
	).toBeDisabled();
	const destination = page.getByRole( 'tab', {
		name: /^Destination \(\d+\)$/,
	} );
	await expect( destination ).toBeVisible();
	await expect( app( page ) ).toContainText( 'Never published' );

	await destination.click();
	await expectAccessible( page );
	await page
		.getByLabel( 'Send to (HTTPS address)' )
		.fill( 'https://example.com/browser-test' );
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect( app( page ).getByText( 'Draft saved.' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Publish', exact: true } ).click();
	await expect( app( page ).getByText( /^Published\./ ) ).toBeVisible();

	// Publishing does not start sending; enabling is a separate, explicit step.
	await page.getByRole( 'button', { name: 'Enable', exact: true } ).click();
	await expect(
		app( page ).getByText( /^Enabled\. The flow sends/ )
	).toBeVisible();
} );

test( 'previews a flow against a sample and sends nothing', async ( {
	page,
	requestUtils,
} ) => {
	const before = await deliveryCount( requestUtils );
	await open( page, `view=flow&flow=${ seed().flow }` );
	await page.getByRole( 'button', { name: 'Preview', exact: true } ).click();
	await page.getByRole( 'button', { name: 'Run preview' } ).click();

	const panel = page.getByRole( 'complementary', { name: 'Preview' } );
	await expect( panel ).toContainText( 'post_published' );
	await expect( panel ).toContainText( 'Evaluation steps' );
	await expectAccessible( page );

	expect( await deliveryCount( requestUtils ) ).toBe( before );
} );
