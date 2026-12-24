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
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\System\ResumeHold;
use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;

/**
 * Plugin lifecycle (ARCHITECTURE.md §15).
 *
 * Activation grants the custom capabilities to administrators on the current site, places a
 * resume hold, applies the schema migrations and records the site's origin for the send gate
 * if none is recorded. The hold is lifted once no delivery is shown to be waiting; deliveries
 * left waiting require an acknowledgement before any is sent (ResumeHold). Activation fails if
 * the hold cannot be stored. A failed migration does not block activation: the health screen
 * reports it, delivery stays off until the schema is current, and the hold is settled then. Deactivation cancels the
 * plugin's own scheduled actions. There are no sample flows. Network activation is refused
 * until per-site migration and queue tests exist (§2).
 */
final class Lifecycle {

	/**
	 * Stops a network activation on a multisite network, before anything is written.
	 *
	 * @param bool $network_wide Whether WordPress is network-activating the plugin.
	 * @param bool $multisite    Whether the site is part of a multisite network.
	 */
	public static function refuse_network_activation( bool $network_wide, bool $multisite ): void {
		if ( $network_wide && $multisite ) {
			wp_die(
				esc_html__( 'Webhook Craft does not support network activation yet. Activate it on individual sites instead.', 'webhook-craft' ),
				esc_html__( 'Plugin activation failed', 'webhook-craft' ),
				array( 'back_link' => true )
			);
		}
	}

	/**
	 * Activation handler.
	 *
	 * @param bool $network_wide Whether WordPress is network-activating the plugin.
	 */
	public static function activate( bool $network_wide ): void {
		self::refuse_network_activation( $network_wide, is_multisite() );

		Capabilities::grant_defaults();

		// Work left waiting from before a deactivation is not resent without an
		// acknowledgement (§15, ADR-0018): held first, lifted only when shown unnecessary.
		if ( ! ResumeHold::place() ) {
			wp_die(
				esc_html__( 'Webhook Craft could not save a required setting, so it was not activated. Check the database and try again.', 'webhook-craft' ),
				esc_html__( 'Plugin activation failed', 'webhook-craft' ),
				array( 'back_link' => true )
			);
		}

		global $wpdb;

		$migrator = Plugin::migrator();
		$migrator->migrate();
		SiteOrigin::record_if_absent();
		ResumeHold::settle( $migrator->status(), new DeliveryQueue( $wpdb, new SystemClock() ) );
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
