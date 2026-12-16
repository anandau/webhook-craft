<?php
/**
 * Capability plan.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Admin;

/**
 * Custom capabilities (ARCHITECTURE.md §12). Granted to administrators only by default.
 *
 * Every REST route and admin screen must check one of these, plus object-level permissions
 * where a source record is involved. A nonce is never a substitute for a capability.
 */
final class Capabilities {

	public const MANAGE_FLOWS       = 'webhook_craft_manage_flows';
	public const MANAGE_CREDENTIALS = 'webhook_craft_manage_credentials';
	public const VIEW_LOGS          = 'webhook_craft_view_logs';
	public const SEND_TESTS         = 'webhook_craft_send_tests';
	public const REPLAY             = 'webhook_craft_replay';
	public const MANAGE_SETTINGS    = 'webhook_craft_manage_settings';
	public const VIEW_SENSITIVE     = 'webhook_craft_view_sensitive';

	public const DEFAULT_ROLE = 'administrator';

	/**
	 * All plugin capabilities.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::MANAGE_FLOWS,
			self::MANAGE_CREDENTIALS,
			self::VIEW_LOGS,
			self::SEND_TESTS,
			self::REPLAY,
			self::MANAGE_SETTINGS,
			self::VIEW_SENSITIVE,
		);
	}

	/**
	 * Grants every plugin capability to the default role on the current site. Idempotent.
	 */
	public static function grant_defaults(): void {
		$role = get_role( self::DEFAULT_ROLE );
		if ( null === $role ) {
			return;
		}

		foreach ( self::all() as $capability ) {
			$role->add_cap( $capability );
		}
	}
}
