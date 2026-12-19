/**
 * Browser tests (decisions D32, D46, D48 to D50; ADR-0023). They run against the disposable
 * site of .wp-env.e2e.json only, which never sends: it is not a production site, so the send
 * gate holds every delivery, and WordPress blocks outbound HTTP.
 */
import path from 'node:path';

import { defineConfig, devices } from '@playwright/test';

const artifacts = path.join( process.cwd(), 'artifacts', 'e2e' );
process.env.WP_BASE_URL ??= 'http://localhost:8892';
process.env.WP_ARTIFACTS_PATH ??= artifacts;
process.env.STORAGE_STATE_PATH ??= path.join( artifacts, 'admin.json' );

export default defineConfig( {
	testDir: './specs',
	outputDir: path.join( artifacts, 'results' ),
	globalSetup: './global-setup.ts',
	reporter: process.env.CI ? [ [ 'github' ], [ 'list' ] ] : [ [ 'list' ] ],
	forbidOnly: !! process.env.CI,
	// The specs share one seeded site, so they run one at a time and are never retried:
	// a flaky test is a failure to fix, not to hide.
	workers: 1,
	fullyParallel: false,
	retries: 0,
	timeout: 60_000,
	use: {
		baseURL: process.env.WP_BASE_URL,
		headless: true,
		locale: 'en-US',
		// The browser is in another zone than the site: dates must follow the site (D47).
		timezoneId: 'America/New_York',
		viewport: { width: 1280, height: 800 },
		storageState: process.env.STORAGE_STATE_PATH,
		actionTimeout: 10_000,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		contextOptions: { reducedMotion: 'reduce', strictSelectors: true },
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
} );
