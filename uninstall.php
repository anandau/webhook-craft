<?php
/**
 * Uninstall: deletes the plugin's data only when an administrator opted in (ARCHITECTURE.md
 * §15; ADR-0027). By default every table and option is kept.
 *
 * @package WPVibes\WebhookCraft
 */

// This file must stay parseable by old PHP versions; modern code lives in src/.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.1', '<' ) || ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	return;
}

require_once __DIR__ . '/vendor/autoload.php';

\WPVibes\WebhookCraft\Bootstrap\Uninstaller::run();
