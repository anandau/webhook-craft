/**
 * Shared helpers for the browser tests.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';

import AxeBuilder from '@axe-core/playwright';
import { expect } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';

/**
 * The plugin's own part of the screen. WordPress repeats every notice in a hidden live region
 * for screen readers, so text is looked for here.
 *
 * @param page Page.
 */
export function app( page: Page ): Locator {
	return page.locator( '#webhook-craft-admin-root' );
}

export interface Seed {
	flow: number;
	delivered: number;
	failed: number;
	unknown: number;
	queued: number;
	/** A user holding only the capability to read delivery logs. */
	reader: { login: string; password: string };
}

export function seed(): Seed {
	return JSON.parse(
		readFileSync(
			path.join( process.env.WP_ARTIFACTS_PATH!, 'seed.json' ),
			'utf8'
		)
	) as Seed;
}

/**
 * Opens a screen of the admin application and waits for it to render.
 *
 * @param page  Page.
 * @param query Query parameters after page=webhook-craft.
 */
export async function open( page: Page, query = '' ): Promise< void > {
	await page.goto(
		`/wp-admin/admin.php?page=webhook-craft${ query === '' ? '' : '&' }${ query }`
	);
	await expect(
		page.locator( '#webhook-craft-admin-root .webhook-craft-admin' )
	).toBeVisible();
}

/**
 * Scans the plugin's part of the screen, dialogs included, against WCAG 2.1 A and AA (D49).
 * WordPress's own admin chrome around it is not ours to fix, so it is left out.
 *
 * @param page Page.
 */
export async function expectAccessible( page: Page ): Promise< void > {
	const result = await new AxeBuilder( { page } )
		.include( '#webhook-craft-admin-root' )
		.include( '.components-modal__screen-overlay' )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] )
		.analyze();
	expect(
		result.violations.map( ( violation ) => ( {
			id: violation.id,
			nodes: violation.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) )
	).toEqual( [] );
}
