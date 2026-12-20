/**
 * Checkout browser tests (decision D56): real cash-on-delivery orders on the classic and the
 * block checkout, and the pilot payload built in the editor. They run against the disposable
 * site of .wp-env.e2e-woocommerce.json only, which never sends (D50): it is not a production
 * site, so the send gate holds every delivery, and WordPress blocks outbound HTTP.
 */
import path from 'node:path';

import { defineConfig, devices } from '@playwright/test';

const artifacts = path.join( process.cwd(), 'artifacts', 'e2e-woocommerce' );
process.env.WP_BASE_URL ??= 'http://localhost:8896';
process.env.WP_ARTIFACTS_PATH ??= artifacts;
process.env.STORAGE_STATE_PATH ??= path.join( artifacts, 'admin.json' );

export default defineConfig( {
	testDir: './woocommerce',
	outputDir: path.join( artifacts, 'results' ),
	globalSetup: './woocommerce/global-setup.ts',
	reporter: process.env.CI ? [ [ 'github' ], [ 'list' ] ] : [ [ 'list' ] ],
	forbidOnly: !! process.env.CI,
	// The specs share one seeded store, so they run one at a time and are never retried:
	// a flaky test is a failure to fix, not to hide.
	workers: 1,
	fullyParallel: false,
	retries: 0,
	timeout: 120_000,
	use: {
		baseURL: process.env.WP_BASE_URL,
		headless: true,
		locale: 'en-US',
		timezoneId: 'America/New_York',
		viewport: { width: 1280, height: 900 },
		storageState: process.env.STORAGE_STATE_PATH,
		actionTimeout: 15_000,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		contextOptions: { reducedMotion: 'reduce', strictSelectors: true },
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
} );
