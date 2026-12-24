<?php
/**
 * Agent access settings.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Settings;

use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * Which groups of agent tools are switched on (docs/PHASE_6_PLAN.md D79; ADR-0029). Every
 * group is off unless an administrator turns it on, and a group that is off registers no
 * ability at all.
 *
 * - The setting is one option holding `'1'` for each group switched on. Anything else stored,
 *   including a damaged option, reads as off.
 * - Only the groups that have tools can be switched: `discovery` (6A), and `read`, `drafts` and
 *   `logs` (6B). The MCP switch arrives with its job in 6C, so no switch does nothing.
 * - The switches are independent: turning one on turns on nothing else.
 *
 * Saving sends nothing and changes no flow or delivery.
 */
final class AgentSettings {

	public const OPTION = 'webhook_craft_agent_access';

	/**
	 * Discovery, validation, local transform and synthetic preview tools.
	 */
	public const DISCOVERY = 'discovery';

	/**
	 * Reading flows: safe summaries and definitions without the destination.
	 */
	public const READ = 'read';

	/**
	 * Creating and changing drafts only; never publishing, enabling or the destination.
	 */
	public const DRAFTS = 'drafts';

	/**
	 * Delivery logs: summaries, attempts and codes; never a request, response, URL or header.
	 */
	public const LOGS = 'logs';

	/**
	 * Groups that can be switched on now.
	 */
	public const GROUPS = array( self::DISCOVERY, self::READ, self::DRAFTS, self::LOGS );

	/**
	 * Whether a group is switched on.
	 *
	 * @param string $group Group.
	 */
	public static function enabled( string $group ): bool {
		$stored = get_option( self::OPTION, array() );

		return in_array( $group, self::GROUPS, true ) && is_array( $stored ) && '1' === ( $stored[ $group ] ?? null );
	}

	/**
	 * Whether any group is switched on.
	 */
	public static function any_enabled(): bool {
		foreach ( self::GROUPS as $group ) {
			if ( self::enabled( $group ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks a change before anything is written.
	 *
	 * @param array<string, bool> $changes New value by group.
	 * @throws PersistenceException When a group is unknown.
	 */
	public static function check( array $changes ): void {
		foreach ( array_keys( $changes ) as $group ) {
			if ( ! in_array( $group, self::GROUPS, true ) ) {
				throw new PersistenceException( 'webhook_craft_agent_group_unknown' );
			}
		}
	}

	/**
	 * Saves the switches given; the others keep their value.
	 *
	 * @param array<string, bool> $changes New value by group.
	 * @throws PersistenceException When a group is unknown or the change could not be saved.
	 */
	public static function save( array $changes ): void {
		self::check( $changes );

		$next = array();
		foreach ( self::GROUPS as $group ) {
			$on = $changes[ $group ] ?? self::enabled( $group );
			if ( $on ) {
				$next[ $group ] = '1';
			}
		}

		if ( self::stored() === $next ) {
			return;
		}

		update_option( self::OPTION, $next, false );
		foreach ( self::GROUPS as $group ) {
			if ( isset( $next[ $group ] ) !== self::enabled( $group ) ) {
				throw new PersistenceException( 'webhook_craft_setting_not_saved' );
			}
		}
	}

	/**
	 * The switches for the REST answer, with whether this WordPress offers the Abilities API.
	 *
	 * @return array{agent_access: array<string, bool>}
	 */
	public static function state(): array {
		$state = array( 'available' => self::api_available() );
		foreach ( self::GROUPS as $group ) {
			$state[ $group ] = self::enabled( $group );
		}

		return array( 'agent_access' => $state );
	}

	/**
	 * Whether this WordPress has the Abilities API (WordPress 6.9 and later).
	 */
	public static function api_available(): bool {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' ) && class_exists( 'WP_Ability' );
	}

	/**
	 * The groups stored as on, normalized.
	 *
	 * @return array<string, string>
	 */
	private static function stored(): array {
		$stored = array();
		foreach ( self::GROUPS as $group ) {
			if ( self::enabled( $group ) ) {
				$stored[ $group ] = '1';
			}
		}

		return $stored;
	}
}
