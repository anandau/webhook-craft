/**
 * Delivery history and detail on seeded records (D50): states in words, the masked request,
 * cancel and replay behind their confirmations, and times in the site's zone (D47).
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import { expectAccessible, open, seed } from '../support';

test( 'lists deliveries with their states in words', async ( { page } ) => {
	await open( page, 'view=deliveries' );
	await expect(
		page.getByText( 'Accepted by the destination' ).first()
	).toBeVisible();
	await expect(
		page.getByText( 'Uncertain (may have arrived)' ).first()
	).toBeVisible();
	await expectAccessible( page );
} );

test( 'shows a delivered request masked, in the site timezone', async ( {
	page,
} ) => {
	await open( page, `view=delivery&delivery=${ seed().delivered }` );
	await expect(
		page.getByRole( 'heading', { name: `Delivery #${ seed().delivered }` } )
	).toBeVisible();
	await expect( page.getByText( 'https://example.com/' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'example.com' ).first() ).toBeVisible();
	// The site is set to Asia/Kolkata; the browser runs in New York.
	await expect( page.getByText( /GMT\+5:30/ ).first() ).toBeVisible();
	await expectAccessible( page );
} );

test( 'cancels a waiting delivery only after confirmation', async ( {
	page,
} ) => {
	await open( page, `view=delivery&delivery=${ seed().queued }` );
	await page.getByRole( 'button', { name: 'Cancel delivery' } ).click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Cancel this delivery?',
	} );
	await expectAccessible( page );
	await dialog.getByRole( 'button', { name: 'Keep it' } ).click();
	await expect( dialog ).toHaveCount( 0 );

	await page.getByRole( 'button', { name: 'Cancel delivery' } ).click();
	await dialog.getByRole( 'button', { name: 'Cancel delivery' } ).click();
	await expect( page.getByText( 'Delivery cancelled.' ) ).toBeVisible();
} );

test( 'replays only after the duplicate risk is acknowledged', async ( {
	page,
} ) => {
	await open( page, `view=delivery&delivery=${ seed().unknown }` );
	await page.getByRole( 'button', { name: 'Replay…' } ).click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Replay this delivery?',
	} );
	const queue = dialog.getByRole( 'button', { name: 'Queue replay' } );
	await expect( queue ).toBeDisabled();
	await expectAccessible( page );

	await dialog
		.getByLabel( 'I understand the receiver may get this data twice.' )
		.check();
	await queue.click();
	await expect( page.getByText( /^Replay queued/ ) ).toBeVisible();
} );
