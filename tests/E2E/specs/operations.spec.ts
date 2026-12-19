/**
 * Credentials and sending controls (ARCHITECTURE.md §17.3 item 5): a secret is written once
 * and never shown or returned; pause and resume ask what happens to waiting deliveries.
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import { app, expectAccessible, open } from '../support';

const SECRET = 'e2e-synthetic-token-not-a-real-secret';

test( 'adds, replaces and revokes a credential without ever showing its secret', async ( {
	page,
	requestUtils,
} ) => {
	await open( page, 'view=credentials' );
	await page.getByRole( 'button', { name: 'Add credential' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Add credential' } );
	await dialog.getByLabel( 'Name' ).fill( 'Browser token' );
	await dialog.getByLabel( 'Token' ).fill( SECRET );
	await expect( dialog.getByLabel( 'Token' ) ).toHaveAttribute(
		'type',
		'password'
	);
	await expectAccessible( page );
	await dialog.getByRole( 'button', { name: 'Add credential' } ).click();

	await expect(
		page.getByRole( 'cell', { name: 'Browser token' } )
	).toBeVisible();
	await expect( page.locator( 'body' ) ).not.toContainText( SECRET );
	const listed = await requestUtils.rest( {
		path: '/webhook-craft/v1/credentials',
	} );
	expect( JSON.stringify( listed ) ).not.toContain( SECRET );
	await expectAccessible( page );

	await page
		.getByRole( 'button', { name: 'Replace secret for Browser token' } )
		.click();
	const replace = page.getByRole( 'dialog', {
		name: 'Replace the secret of Browser token',
	} );
	await replace.getByLabel( 'Token' ).fill( `${ SECRET }-2` );
	await replace.getByRole( 'button', { name: 'Replace secret' } ).click();
	await expect( replace ).toHaveCount( 0 );

	await page.getByRole( 'button', { name: 'Revoke Browser token' } ).click();
	const revoke = page.getByRole( 'dialog', {
		name: 'Revoke Browser token?',
	} );
	await revoke.getByRole( 'button', { name: 'Revoke' } ).click();
	await expect( revoke ).toHaveCount( 0 );
	await expect( page.locator( 'body' ) ).not.toContainText( SECRET );
} );

test( 'pauses sending, and resuming asks what happens to waiting deliveries', async ( {
	page,
} ) => {
	await open( page, 'view=status' );
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Pause sending' } ).click();
	await expect( app( page ).getByText( /^Sending paused\./ ) ).toBeVisible();

	await page.getByRole( 'button', { name: 'Resume sending…' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Resume sending?' } );
	const confirm = dialog.getByRole( 'button', { name: 'Confirm' } );
	await expect( confirm ).toBeDisabled();
	await expectAccessible( page );
	await dialog.getByLabel( 'Send them as their turn comes' ).check();
	await confirm.click();
	await expect( dialog ).toHaveCount( 0 );
	await expect(
		page.getByRole( 'button', { name: 'Pause sending' } )
	).toBeVisible();
} );
