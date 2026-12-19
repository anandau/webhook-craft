/**
 * Screens follow capabilities: a user who may only read delivery logs sees the delivery
 * screens, no flows, credentials or status, and no replay or cancel.
 */
import { expect, test } from '@playwright/test';

import { expectAccessible, seed } from '../support';

test.use( { storageState: { cookies: [], origins: [] } } );

test( 'a log reader sees deliveries only, without actions', async ( {
	page,
} ) => {
	const { reader, failed } = seed();
	await page.goto( '/wp-login.php' );
	await page.getByLabel( 'Username or Email Address' ).fill( reader.login );
	await page
		.getByLabel( 'Password', { exact: true } )
		.fill( reader.password );
	await page.getByRole( 'button', { name: 'Log In' } ).click();
	await page.waitForURL( /wp-admin/ );

	// An address naming a screen the user may not open shows an allowed one.
	await page.goto(
		'/wp-admin/admin.php?page=webhook-craft&view=credentials'
	);
	const navigation = page.getByRole( 'navigation', {
		name: 'Webhook Craft',
	} );
	await expect( navigation.getByRole( 'link' ) ).toHaveText( [
		'Deliveries',
	] );

	await page.goto(
		`/wp-admin/admin.php?page=webhook-craft&view=delivery&delivery=${ failed }`
	);
	await expect(
		page.getByRole( 'heading', { name: `Delivery #${ failed }` } )
	).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Replay…' } ) ).toHaveCount(
		0
	);
	await expect(
		page.getByRole( 'button', { name: 'Cancel delivery' } )
	).toHaveCount( 0 );
	await expectAccessible( page );
} );
