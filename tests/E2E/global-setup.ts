/**
 * Logs the administrator in once and seeds the site (D50): the seed's IDs are written next to
 * the login state for the specs to read.
 */
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';

import { request } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

export default async function globalSetup(): Promise< void > {
	// Both are set by playwright.config.ts before this runs.
	const baseURL = process.env.WP_BASE_URL!;
	const context = await request.newContext( { baseURL } );
	const utils = new RequestUtils( context, {
		baseURL,
		storageStatePath: process.env.STORAGE_STATE_PATH!,
	} );
	await utils.setupRest();
	await context.dispose();

	const output = execFileSync(
		'npx',
		[
			'wp-env',
			'--config=.wp-env.e2e.json',
			'run',
			'cli',
			'wp',
			'eval',
			// Required rather than run with eval-file, which cannot take its strict_types declaration.
			"require ABSPATH . 'wp-content/plugins/webhook-craft/tests/E2E/seed.php';",
		],
		{ encoding: 'utf8' }
	);
	const line = output
		.split( '\n' )
		.find( ( candidate ) => candidate.startsWith( 'WEBHOOK_CRAFT_SEED=' ) );
	if ( line === undefined ) {
		throw new Error( 'The seed script printed no IDs.' );
	}
	const directory = process.env.WP_ARTIFACTS_PATH!;
	mkdirSync( directory, { recursive: true } );
	writeFileSync(
		path.join( directory, 'seed.json' ),
		line.slice( 'WEBHOOK_CRAFT_SEED='.length )
	);
}
