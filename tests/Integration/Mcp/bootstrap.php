<?php
/**
 * PHPUnit bootstrap for the MCP Adapter suite (docs/PHASE_6_PLAN.md D82; ADR-0031).
 *
 * Runs in the disposable site of `.wp-env.mcp.json`, which installs the MCP Adapter 0.7.4 from
 * WordPress.org for the tests only; the plugin never ships or requires it. The suite refuses to
 * run unless the adapter is active, so it can never pass without exercising it.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/bootstrap.php';

if ( ! class_exists( \WP\MCP\Core\McpAdapter::class ) || ! function_exists( 'wp_register_ability' ) ) {
	fwrite( STDERR, "The MCP suite needs WordPress 6.9 or later with the MCP Adapter active (.wp-env.mcp.json).\n" );
	exit( 1 );
}
