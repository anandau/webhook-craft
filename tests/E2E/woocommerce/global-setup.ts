/**
 * Logs the administrator in once and seeds the checkout site (D50, D56): the seed's IDs and
 * page paths are written next to the login state for the specs to read.
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';

import { request } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

import { wpEval } from './site';

export default async function globalSetup(): Promise< void > {
	// Both are set by playwright.woocommerce.config.ts before this runs.
	const baseURL = process.env.WP_BASE_URL!;
	const context = await request.newContext( { baseURL } );
	const utils = new RequestUtils( context, {
		baseURL,
		storageStatePath: process.env.STORAGE_STATE_PATH!,
	} );
	await utils.setupRest();
	await context.dispose();

	const directory = process.env.WP_ARTIFACTS_PATH!;
	mkdirSync( directory, { recursive: true } );
	writeFileSync(
		path.join( directory, 'seed.json' ),
		wpEval( 'seed.php', 'WEBHOOK_CRAFT_SEED=' )
	);
}
