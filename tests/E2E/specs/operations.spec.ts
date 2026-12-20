/**
 * Credentials and sending controls (ARCHITECTURE.md §17.3 item 5): a secret is written once
 * and never shown or returned; pause and resume ask what happens to waiting deliveries.
 */
import type { Page } from '@playwright/test';
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import { app, expectAccessible, open } from '../support';

const SECRET = 'e2e-synthetic-token-not-a-real-secret';
const REPLACEMENT = 'e2e-synthetic-replacement-not-a-real-secret';
const SECRETS = [ SECRET, REPLACEMENT ];

/**
 * Runs an action and returns the text of the credential request it makes, so the answer
 * the browser actually received is checked, not a later read.
 *
 * @param page   Page.
 * @param method HTTP method of the expected request.
 * @param action What triggers it.
 */
async function answerTo(
	page: Page,
	method: string,
	action: () => Promise< void >
): Promise< string > {
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( candidate ) =>
				candidate.request().method() === method &&
				decodeURIComponent( candidate.url() ).includes(
					'webhook-craft/v1/credentials'
				)
		),
		action(),
	] );
	expect( response.ok() ).toBe( true );
	return response.text();
}

/**
 * Neither secret anywhere on the page: in its text, or in the value of any field.
 *
 * @param page Page.
 */
async function expectNoSecretShown( page: Page ): Promise< void > {
	const text = ( await page.locator( 'body' ).innerText() ) ?? '';
	const values = await page
		.locator( 'input, textarea' )
		.evaluateAll( ( fields ) =>
			fields.map( ( field ) => ( field as HTMLInputElement ).value )
		);
	for ( const secret of SECRETS ) {
		expect( text ).not.toContain( secret );
		expect( values.join( '\n' ) ).not.toContain( secret );
	}
}

function expectNoSecretIn( body: string ): void {
	for ( const secret of SECRETS ) {
		expect( body ).not.toContain( secret );
	}
}

test( 'adds, replaces and revokes a credential without ever showing its secret', async ( {
	page,
	requestUtils,
} ) => {
	const listed = async () =>
		JSON.stringify(
			await requestUtils.rest( {
				path: '/webhook-craft/v1/credentials',
				params: { status: 'all' },
			} )
		);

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
	expectNoSecretIn(
		await answerTo( page, 'POST', () =>
			dialog.getByRole( 'button', { name: 'Add credential' } ).click()
		)
	);

	await expect(
		page.getByRole( 'cell', { name: 'Browser token' } )
	).toBeVisible();
	await expectNoSecretShown( page );
	expectNoSecretIn( await listed() );
	await expectAccessible( page );

	await page
		.getByRole( 'button', { name: 'Replace secret for Browser token' } )
		.click();
	const replace = page.getByRole( 'dialog', {
		name: 'Replace the secret of Browser token',
	} );
	await expect( replace ).toBeVisible();
	await replace.getByLabel( 'Token' ).fill( REPLACEMENT );
	await expect( replace.getByLabel( 'Token' ) ).toHaveAttribute(
		'type',
		'password'
	);
	await expectAccessible( page );
	expectNoSecretIn(
		await answerTo( page, 'PATCH', () =>
			replace.getByRole( 'button', { name: 'Replace secret' } ).click()
		)
	);
	await expect( replace ).toHaveCount( 0 );
	await expectNoSecretShown( page );
	expectNoSecretIn( await listed() );

	await page.getByRole( 'button', { name: 'Revoke Browser token' } ).click();
	const revoke = page.getByRole( 'dialog', {
		name: 'Revoke Browser token?',
	} );
	await expect( revoke ).toBeVisible();
	await expectAccessible( page );
	expectNoSecretIn(
		await answerTo( page, 'DELETE', () =>
			revoke.getByRole( 'button', { name: 'Revoke' } ).click()
		)
	);
	await expect( revoke ).toHaveCount( 0 );
	await expectNoSecretShown( page );
	expectNoSecretIn( await listed() );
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
