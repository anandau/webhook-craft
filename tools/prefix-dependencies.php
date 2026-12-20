<?php
/**
 * Bundles the runtime libraries listed in composer.json `extra.strauss.packages` under the
 * plugin's own namespace prefix, so another plugin's copy of the same library can never
 * replace ours (decision D54, docs/adr/0024-phone-normalization-dependency.md).
 *
 * Runs from Composer's post-install and post-update scripts. It fetches the pinned Strauss
 * release once, refuses it unless its SHA-256 matches, runs it, and removes the alias file
 * Strauss writes for development: that file would map the library's original class names to
 * our copy and hand it to other plugins.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

const WEBHOOK_CRAFT_STRAUSS_VERSION = '0.32.0';
const WEBHOOK_CRAFT_STRAUSS_SHA256  = '9315eda6276c0dc1bf4f485109762346e240c52ca874fde600876d132a061a93';

$webhook_craft_root = dirname( __DIR__ );
$webhook_craft_phar = $webhook_craft_root . '/tools/bin/strauss-' . WEBHOOK_CRAFT_STRAUSS_VERSION . '.phar';

if ( ! is_file( $webhook_craft_phar ) || ! hash_equals( WEBHOOK_CRAFT_STRAUSS_SHA256, (string) hash_file( 'sha256', $webhook_craft_phar ) ) ) {
	if ( ! is_dir( dirname( $webhook_craft_phar ) ) && ! mkdir( dirname( $webhook_craft_phar ), 0755, true ) ) {
		fwrite( STDERR, "Cannot create tools/bin.\n" );
		exit( 1 );
	}

	$webhook_craft_download = @file_get_contents( 'https://github.com/BrianHenryIE/strauss/releases/download/' . WEBHOOK_CRAFT_STRAUSS_VERSION . '/strauss.phar' );
	if ( false === $webhook_craft_download || ! hash_equals( WEBHOOK_CRAFT_STRAUSS_SHA256, hash( 'sha256', $webhook_craft_download ) ) ) {
		fwrite( STDERR, 'Strauss ' . WEBHOOK_CRAFT_STRAUSS_VERSION . " could not be downloaded, or its checksum did not match. Nothing was prefixed.\n" );
		exit( 1 );
	}

	if ( false === file_put_contents( $webhook_craft_phar, $webhook_craft_download ) ) {
		fwrite( STDERR, "Cannot write the Strauss phar.\n" );
		exit( 1 );
	}
}

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $webhook_craft_phar ) . ' --parallel=false', $webhook_craft_status );
if ( 0 !== $webhook_craft_status ) {
	exit( $webhook_craft_status );
}

$webhook_craft_aliases = $webhook_craft_root . '/vendor/composer/autoload_aliases.php';
if ( is_file( $webhook_craft_aliases ) && ! unlink( $webhook_craft_aliases ) ) {
	fwrite( STDERR, "Cannot remove vendor/composer/autoload_aliases.php.\n" );
	exit( 1 );
}

if ( ! is_readable( $webhook_craft_root . '/vendor-prefixed/autoload.php' ) ) {
	fwrite( STDERR, "Strauss did not write vendor-prefixed/autoload.php.\n" );
	exit( 1 );
}
