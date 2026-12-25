/**
 * Flows: create from the list, with the add-flow wizard or as an empty draft, publish only
 * once valid, enable explicitly, and preview without sending (ARCHITECTURE.md §17.3 items 1
 * to 3).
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
	await expect(
		page.getByRole( 'heading', { name: 'What should start this flow?' } )
	).toBeVisible();
	// Leaving the wizard at once keeps an empty draft to finish in the editor.
	await page
		.getByRole( 'button', { name: 'Save as draft and exit' } )
		.click();
	await expect( page.getByLabel( 'Flow name' ) ).toHaveValue( 'New flow' );
	await page.getByLabel( 'Flow name' ).fill( 'Browser flow' );
	await expectAccessible( page );

	// A new flow starts with no trigger chosen (UX-08); triggers are grouped by source.
	await expect( app( page ) ).toContainText( 'No trigger chosen' );
	await page.getByRole( 'button', { name: 'Choose a trigger…' } ).click();
	const picker = page.getByRole( 'dialog', { name: 'Choose a trigger' } );
	await expect( picker ).toBeVisible();
	await expectAccessible( page );
	// The search box narrows the list; the chosen trigger shows on the card.
	await picker.getByLabel( 'Search triggers' ).fill( 'published' );
	await picker.locator( '[data-trigger-id="wp.post.published"]' ).click();
	await expect( picker ).toBeHidden();
	await expect(
		page.getByRole( 'button', { name: 'Change trigger…' } )
	).toBeVisible();

	// Saved without a destination: the server lists the problem on its tab, and Publish stays
	// unavailable until the draft has none.
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect( app( page ).getByText( 'Draft saved.' ) ).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Publish', exact: true } )
	).toBeDisabled();
	const destination = page.getByRole( 'tab', {
		name: /^Destination \(\d+\) /,
	} );
	await expect( destination ).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Status: Draft' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'switch', { name: 'Sending' } )
	).toBeDisabled();

	await destination.click();
	await expectAccessible( page );
	await page
		.getByLabel( 'Send to (HTTPS address)' )
		.fill( 'https://example.com/browser-test' );
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect( app( page ).getByText( 'Draft saved.' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Publish', exact: true } ).click();
	await expect( app( page ).getByText( /^Published\./ ) ).toBeVisible();

	await expect(
		page.getByRole( 'button', { name: 'Status: Live', exact: true } )
	).toBeVisible();

	// Publishing does not start sending; turning sending on is a separate, explicit step.
	const sending = page.getByRole( 'switch', { name: 'Sending' } );
	await expect( sending ).not.toBeChecked();
	await sending.click();
	await expect(
		app( page ).getByText( /^Enabled\. The flow sends/ )
	).toBeVisible();

	// An edit to the live flow is reviewed before it goes live, and can be discarded.
	await page.getByRole( 'tab', { name: /^Delivery / } ).click();
	await page.getByLabel( 'Attempts', { exact: true } ).selectOption( '3' );
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect(
		page.getByRole( 'button', {
			name: 'Status: Live · edited',
		} )
	).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: 'Delivery Up to 3 attempts' } )
	).toBeVisible();

	await page.getByRole( 'button', { name: 'Publish changes' } ).click();
	const review = page.getByRole( 'dialog', { name: 'Review edits' } );
	await expect( review ).toContainText( 'Attempts: 5 → 3' );
	await expect( review ).toContainText( 'This flow is sending' );
	await expectAccessible( page );
	await review.getByRole( 'button', { name: 'Keep editing' } ).click();

	// The published revisions, and one of them, are read-only.
	await page.getByRole( 'button', { name: 'More actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Revisions (1)' } ).click();
	const revisions = page.getByRole( 'dialog', { name: 'Revisions' } );
	await expect( revisions ).toContainText( 'Revision 1' );
	await expectAccessible( page );
	await revisions.getByRole( 'button', { name: 'View' } ).click();
	const live = page.getByRole( 'dialog', {
		name: 'Live version (revision 1)',
	} );
	await expect( live ).toContainText( 'Up to 5 attempts' );
	await expectAccessible( page );
	await live.getByRole( 'button', { name: 'Close' } ).last().click();

	await page.getByRole( 'button', { name: 'More actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Discard edits…' } ).click();
	const discard = page.getByRole( 'dialog', {
		name: 'Discard unpublished edits?',
	} );
	await expect( discard ).toBeVisible();
	await expectAccessible( page );
	await discard.getByRole( 'button', { name: 'Discard edits' } ).click();
	await expect(
		page.getByRole( 'button', { name: 'Status: Live', exact: true } )
	).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: 'Delivery Up to 5 attempts' } )
	).toBeVisible();
} );

test( 'creates a flow step by step with the add-flow wizard, as a draft that sends nothing', async ( {
	page,
	requestUtils,
} ) => {
	const before = await deliveryCount( requestUtils );
	await open( page );
	await page.getByRole( 'button', { name: 'Add flow', exact: true } ).click();
	const next = page.getByRole( 'button', { name: 'Next', exact: true } );
	await expect( next ).toBeDisabled();
	await expectAccessible( page );

	// Trigger.
	await app( page ).getByLabel( 'Search triggers' ).fill( 'published' );
	await app( page )
		.locator( '[data-trigger-id="wp.post.published"]' )
		.click();
	await expect(
		page.getByRole( 'button', { name: 'Change trigger…' } )
	).toBeVisible();
	await expectAccessible( page );
	await next.click();

	// Conditions are optional.
	await expect(
		page.getByRole( 'heading', {
			name: 'Send for every event, or only some?',
		} )
	).toBeVisible();
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Skip', exact: true } ).click();

	// Payload: the usual fields, previewed with sample data.
	await expect(
		page.getByRole( 'heading', { name: 'What data should be sent?' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'region', { name: 'Payload preview' } )
	).toContainText( '"title"' );
	await expectAccessible( page );
	await next.click();

	// Destination.
	await expect( next ).toBeDisabled();
	await page
		.getByLabel( 'Send to (HTTPS address)' )
		.fill( 'https://example.com/wizard-test' );
	await expectAccessible( page );
	await next.click();

	// Delivery, then the review.
	await expectAccessible( page );
	await next.click();
	await expect(
		page.getByRole( 'heading', { name: 'Review and create' } )
	).toBeVisible();
	await page.getByLabel( 'Flow name' ).fill( 'Wizard flow' );
	await expect(
		page.getByRole( 'checkbox', { name: 'Turn on sending now' } )
	).not.toBeChecked();
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Create flow' } ).click();

	await expect(
		page.getByRole( 'heading', { name: '“Wizard flow” is created' } )
	).toBeVisible();
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Open in the editor' } ).click();
	await expect( page.getByLabel( 'Flow name' ) ).toHaveValue( 'Wizard flow' );
	await expect(
		page.getByRole( 'button', { name: 'Status: Draft' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'tab', { name: 'Destination example.com' } )
	).toBeVisible();
	// Nothing was sent: creating a flow never queues a delivery.
	expect( await deliveryCount( requestUtils ) ).toBe( before );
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
