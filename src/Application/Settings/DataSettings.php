<?php
/**
 * Retention and uninstall settings.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Settings;

use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * How long delivery history is kept, and whether uninstalling deletes the plugin's data
 * (ARCHITECTURE.md §11.2 step 7, §14.4, §15; D67; ADR-0027).
 *
 * - **Retention:** whole days from 1 to 90, 30 when not set. Finished deliveries older than
 *   this are purged with their attempts. A stored value outside the range, or not a whole
 *   number, reads as the default, so a damaged option never purges more than 30 days allow.
 * - **Uninstall deletion:** off unless an administrator turns it on. Off, uninstalling keeps
 *   every table and option.
 *
 * Saving either setting sends nothing and changes no delivery.
 */
final class DataSettings {

	public const RETENTION_OPTION = 'webhook_craft_retention_days';

	public const UNINSTALL_OPTION = 'webhook_craft_delete_data_on_uninstall';

	public const DEFAULT_RETENTION_DAYS = 30;

	public const MIN_RETENTION_DAYS = 1;

	public const MAX_RETENTION_DAYS = 90;

	/**
	 * The retention period in days.
	 */
	public static function retention_days(): int {
		$stored = get_option( self::RETENTION_OPTION, null );
		$days   = is_int( $stored ) ? $stored : ( is_string( $stored ) && 1 === preg_match( '/^[1-9][0-9]?\z/', $stored ) ? (int) $stored : null );

		return null !== $days && self::valid_days( $days ) ? $days : self::DEFAULT_RETENTION_DAYS;
	}

	/**
	 * Whether uninstalling deletes the plugin's data.
	 */
	public static function deletes_on_uninstall(): bool {
		return '1' === get_option( self::UNINSTALL_OPTION, '0' );
	}

	/**
	 * Checks a change before anything is written.
	 *
	 * @param int|null $retention_days New retention, or null to keep it.
	 * @throws PersistenceException When the retention is out of range.
	 */
	public static function check( ?int $retention_days ): void {
		if ( null !== $retention_days && ! self::valid_days( $retention_days ) ) {
			throw new PersistenceException( 'webhook_craft_retention_days_invalid' );
		}
	}

	/**
	 * Saves a change; check() must have accepted it.
	 *
	 * @param int|null  $retention_days New retention, or null to keep it.
	 * @param bool|null $delete         New uninstall choice, or null to keep it.
	 * @throws PersistenceException When the change is invalid or could not be saved.
	 */
	public static function save( ?int $retention_days, ?bool $delete ): void {
		self::check( $retention_days );

		$current_days = self::retention_days();
		if ( null !== $retention_days && $retention_days !== $current_days ) {
			update_option( self::RETENTION_OPTION, (string) $retention_days, true );
			$saved_days = self::retention_days();
			if ( $retention_days !== $saved_days ) {
				throw new PersistenceException( 'webhook_craft_setting_not_saved' );
			}
		}

		$current_delete = self::deletes_on_uninstall();
		if ( null !== $delete && $delete !== $current_delete ) {
			update_option( self::UNINSTALL_OPTION, $delete ? '1' : '0', false );
			$saved_delete = self::deletes_on_uninstall();
			if ( $delete !== $saved_delete ) {
				throw new PersistenceException( 'webhook_craft_setting_not_saved' );
			}
		}
	}

	/**
	 * The settings for the REST answer.
	 *
	 * @return array{retention_days: int, delete_data_on_uninstall: bool}
	 */
	public static function state(): array {
		return array(
			'retention_days'           => self::retention_days(),
			'delete_data_on_uninstall' => self::deletes_on_uninstall(),
		);
	}

	/**
	 * Whether a number of days is allowed.
	 *
	 * @param int $days Days.
	 */
	private static function valid_days( int $days ): bool {
		return $days >= self::MIN_RETENTION_DAYS && $days <= self::MAX_RETENTION_DAYS;
	}
}
