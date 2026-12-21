/**
 * No React prop warning on any screen (Phase 5, checkpoint 5C): the components of WordPress
 * 6.6 do not know Button's `accessibleWhenDisabled`, and React warned about it on screens
 * with a disabled button. The browser jobs run on 6.6 and on the latest WordPress.
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import { open, seed } from '../support';

test( 'screens with disabled buttons log no unknown-prop warning', async ( {
	page,
} ) => {
	const messages: string[] = [];
	page.on( 'console', ( message ) => {
		if ( [ 'error', 'warning' ].includes( message.type() ) ) {
			messages.push( message.text() );
		}
	} );

	for ( const query of [
		'',
		`view=flow&flow=${ seed().flow }`,
		'view=credentials',
		'view=status',
		`view=delivery&delivery=${ seed().unknown }`,
	] ) {
		await open( page, query );
	}
	// The replay dialog's confirm button is disabled until its box is ticked.
	await page.getByRole( 'button', { name: 'Replay…' } ).click();
	await expect(
		page.getByRole( 'button', { name: 'Queue replay' } )
	).toHaveAttribute( 'aria-disabled', 'true' );
	await page.keyboard.press( 'Escape' );

	expect(
		messages.filter(
			( text ) =>
				text.includes( 'accessibleWhenDisabled' ) ||
				text.includes( 'does not recognize the' )
		)
	).toEqual( [] );
} );
