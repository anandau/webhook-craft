<?php
/**
 * Composition root.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Admin\AdminPage;
use WPVibes\WebhookCraft\Admin\SystemStatus;

/**
 * Small composition root (ARCHITECTURE.md §2): constructs services with explicit
 * constructor injection and attaches them to WordPress hooks. Domain code never reaches
 * back into this class; there is no service locator.
 *
 * Phase 0 wires only the read-only admin health screen. It registers no triggers, sends
 * nothing and schedules nothing. WooCommerce and AI APIs are optional and only detected.
 */
final class Plugin {

	/**
	 * Whether boot already ran in this request.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Boots the plugin once per request.
	 *
	 * @param string $plugin_file Absolute path of the main plugin file.
	 * @param string $version     Plugin version.
	 */
	public static function boot( string $plugin_file, string $version ): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action(
			'init',
			static function () use ( $plugin_file ): void {
				load_plugin_textdomain( 'webhook-craft', false, dirname( plugin_basename( $plugin_file ) ) . '/languages' );
			}
		);

		if ( is_admin() ) {
			( new AdminPage( $plugin_file, new SystemStatus( $version ) ) )->register();
		}
	}
}
