<?php
/**
 * Shared by the release smoke test (decision D70, checkpoint 5D): `release-setup.php` and
 * `release-run.php`. CI installs the release zip on a clean WordPress, without Node or
 * Composer, and loads the two files with `wp eval "require …"`, in two WP-CLI calls, because triggers
 * are subscribed when the plugin boots. Each prints one line, `WEBHOOK_CRAFT_SMOKE=<step> ok`,
 * which CI checks. They refuse any site other than the disposable release site of
 * .wp-env.release.json.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

if ( ! defined( 'WEBHOOK_CRAFT_RELEASE_SITE' ) || true !== constant( 'WEBHOOK_CRAFT_RELEASE_SITE' ) || 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Refusing to run: this is not the disposable release site (WEBHOOK_CRAFT_RELEASE_SITE).\n" );
	exit( 1 );
}

/**
 * Stops the smoke test with a message and a nonzero exit status.
 *
 * @param string $what What failed.
 */
function webhook_craft_smoke_fail( string $what ): never {
	fwrite( STDERR, "Smoke test failed: {$what}.\n" );
	exit( 1 );
}

/**
 * Stops unless a check holds.
 *
 * @param bool   $check Check.
 * @param string $what  What it checks.
 */
function webhook_craft_smoke_check( bool $check, string $what ): void {
	if ( ! $check ) {
		webhook_craft_smoke_fail( $what );
	}
}

/**
 * The title of the post the smoke test publishes.
 */
const WEBHOOK_CRAFT_SMOKE_TITLE = 'Release smoke test';
