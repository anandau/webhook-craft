<?php
/**
 * Activation and deactivation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Admin\Capabilities;

/**
 * Plugin lifecycle (ARCHITECTURE.md §15).
 *
 * Activation grants the custom capabilities to administrators on the current site and
 * applies the schema migrations. A failed migration does not block activation: the health
 * screen reports it, and persistence and delivery stay off until the schema is current.
 * There are no scheduled actions, sample flows or sends yet. Network activation is refused
 * until per-site migration and queue tests exist (§2).
 */
final class Lifecycle {

	/**
	 * Activation handler.
	 *
	 * @param bool $network_wide Whether WordPress is network-activating the plugin.
	 */
	public static function activate( bool $network_wide ): void {
		if ( $network_wide && is_multisite() ) {
			wp_die(
				esc_html__( 'Webhook Craft does not support network activation yet. Activate it on individual sites instead.', 'webhook-craft' ),
				esc_html__( 'Plugin activation failed', 'webhook-craft' ),
				array( 'back_link' => true )
			);
		}

		Capabilities::grant_defaults();
		Plugin::migrator()->migrate();
	}

	/**
	 * Deactivation handler. Preserves all data, including granted capabilities. Later phases
	 * unschedule only the plugin's own actions here.
	 */
	public static function deactivate(): void {
		// Nothing to stop yet: Phase 0 schedules no work.
	}
}
