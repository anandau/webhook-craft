<?php
/**
 * Uninstaller.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Maintenance\RetentionJob;
use WPVibes\WebhookCraft\Application\Maintenance\VaultResealJob;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Application\Settings\AiSettings;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PluginData;
use WPVibes\WebhookCraft\Infrastructure\System\GlobalPause;
use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;

/**
 * What uninstalling removes (ARCHITECTURE.md §15; D67; ADR-0027).
 *
 * - **By default, nothing.** Each site keeps its tables, options and capabilities unless an
 *   administrator turned on "Delete data on uninstall" for that site.
 * - **With the opt-in, only the plugin's own data on that site:** its tables, its options (the
 *   list below), its capabilities on every role and user, and its own scheduled actions (the
 *   `webhook_craft` group, through Action Scheduler's API when one is loaded). Other plugins'
 *   tables, options and scheduler records are never touched; Action Scheduler keeps its own
 *   history of finished actions and cleans it up itself.
 * - **Multisite:** each site of the network is handled on its own, by its own setting.
 * - The master key is configuration outside the database and is not touched; frozen requests
 *   cannot be decrypted without it in any case.
 */
final class Uninstaller {

	/**
	 * Every option the plugin writes.
	 */
	public const OPTIONS = array(
		Migrator::VERSION_OPTION,
		GlobalPause::OPTION,
		SiteOrigin::OPTION,
		SiteSendGate::RESUME_OPTION,
		DispatchHealth::OPTION,
		VaultResealJob::CURSOR_OPTION,
		VaultResealJob::COMPLETE_OPTION,
		DataSettings::RETENTION_OPTION,
		DataSettings::UNINSTALL_OPTION,
		AgentSettings::OPTION,
		AiSettings::OPTION,
		RetentionJob::HEALTH_OPTION,
		RetentionJob::CURSOR_OPTION,
		FlowLifecycle::DRAFTS_CHECKED_OPTION,
	);

	/**
	 * Uninstalls on every site where the plugin's data is kept.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::site();

			return;
		}

		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			try {
				self::site();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Uninstalls on the current site, when its opt-in is on.
	 *
	 * @return bool Whether data was deleted.
	 * @throws \WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException When a table cannot be dropped.
	 */
	public static function site(): bool {
		if ( ! DataSettings::deletes_on_uninstall() ) {
			return false;
		}

		global $wpdb;

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), SchedulerInterface::GROUP );
		}

		$data = new PluginData( $wpdb );
		$data->drop_tables();

		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( Capabilities::all() as $capability ) {
				$role->remove_cap( $capability );
			}
		}

		$users = $data->users_with_capabilities();
		foreach ( $users as $user_id ) {
			$user = get_userdata( $user_id );
			if ( false === $user ) {
				continue;
			}
			foreach ( Capabilities::all() as $capability ) {
				$user->remove_cap( $capability );
			}
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		return true;
	}
}
