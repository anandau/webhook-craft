<?php
/**
 * The plugin's own database data, for uninstall.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * Database work for uninstalling with the opt-in (ARCHITECTURE.md §15; ADR-0027): dropping
 * the plugin's own tables, and finding users who were given one of its capabilities directly.
 * Nothing here touches another plugin's tables or rows.
 */
final class PluginData {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database.
	 */
	public function __construct( private readonly \wpdb $wpdb ) {
	}

	/**
	 * Drops every table of the current site's plugin schema.
	 *
	 * @throws PersistenceException When a drop fails.
	 */
	public function drop_tables(): void {
		$wpdb = $this->wpdb;
		foreach ( array_merge( ...array_values( Schema::tables_by_version() ) ) as $table ) {
			Database::rows( $wpdb, $wpdb->query( (string) $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ) );
		}
	}

	/**
	 * Users of the current site whose own capability list names one of the plugin's
	 * capabilities (`webhook_craft_` prefix), for removing them one by one.
	 *
	 * @return list<int>
	 * @throws PersistenceException When the read fails.
	 */
	public function users_with_capabilities(): array {
		$wpdb = $this->wpdb;
		$ids  = Database::read(
			$wpdb,
			$wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s',
					$wpdb->usermeta,
					$wpdb->get_blog_prefix() . 'capabilities',
					'%' . $wpdb->esc_like( '"webhook_craft_' ) . '%'
				)
			)
		);

		$users = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$users[] = (int) $id;
			}
		}

		return $users;
	}
}
