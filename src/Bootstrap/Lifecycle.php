<?php
/**
 * Activation and deactivation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;

/**
 * Plugin lifecycle (ARCHITECTURE.md §15).
 *
 * Activation grants the custom capabilities to administrators on the current site, applies
 * the schema migrations and records the site's origin for the send gate if none is recorded.
 * If deliveries were left waiting, it requires a resume acknowledgement before any is sent.
 * A failed migration does not block activation: the health screen reports it, and
 * persistence and delivery stay off until the schema is current. Deactivation cancels the
 * plugin's own scheduled actions. There are no sample flows. Network activation is refused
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
		$migrator = Plugin::migrator();
		$migrator->migrate();
		SiteOrigin::record_if_absent();

		// Work left waiting from before a deactivation is not resent without an
		// acknowledgement (§15, ADR-0018).
		if ( Migrator::CURRENT === $migrator->status() ) {
			global $wpdb;

			try {
				if ( ( new DeliveryQueue( $wpdb, new SystemClock() ) )->waiting() > 0 ) {
					update_option( SiteSendGate::RESUME_OPTION, '1', true );
				}
			} catch ( PersistenceException ) {
				// Unknown, so held: sending resumes only after an acknowledgement.
				update_option( SiteSendGate::RESUME_OPTION, '1', true );
			}
		}
	}

	/**
	 * Deactivation handler. Cancels the plugin's own pending background actions (group
	 * `webhook_craft`), so none runs while the plugin is inactive, even when another plugin
	 * keeps Action Scheduler running. Preserves all data, including granted capabilities and
	 * waiting deliveries, whose attempts the watchdog schedules again after reactivation.
	 */
	public static function deactivate(): void {
		if ( ! ( new ActionSchedulerQueue() )->cancel_all() ) {
			( new DispatchHealth() )->record( 'webhook_craft_unschedule_failed' );
		}
	}
}
