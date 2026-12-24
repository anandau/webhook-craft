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
 * - The tool groups are `discovery` (6A), and `read`, `drafts` and `logs` (6B).
 * - The fifth switch, `mcp` (6C, ADR-0031), offers the tools of the discovery, read and log
 *   groups that are on to MCP clients as well. It turns no group on, and draft writing is never
 *   offered to MCP.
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
	 * Also offering the tools of the groups that are on to MCP clients (D79; ADR-0031).
	 */
	public const MCP = 'mcp';

	/**
	 * The tool groups.
	 */
	public const GROUPS = array( self::DISCOVERY, self::READ, self::DRAFTS, self::LOGS );

	/**
	 * The groups whose tools the MCP switch can offer to MCP clients. Never `drafts` (D79).
	 */
	public const MCP_GROUPS = array( self::DISCOVERY, self::READ, self::LOGS );

	/**
	 * Every switch: the tool groups and the MCP switch.
	 */
	public const SWITCHES = array( self::DISCOVERY, self::READ, self::DRAFTS, self::LOGS, self::MCP );

	/**
	 * Whether a switch is on.
	 *
	 * @param string $group Group, or the MCP switch.
	 */
	public static function enabled( string $group ): bool {
		$stored = get_option( self::OPTION, array() );

		return in_array( $group, self::SWITCHES, true ) && is_array( $stored ) && '1' === ( $stored[ $group ] ?? null );
	}

	/**
	 * Whether a group's tools are offered to MCP clients: the MCP switch and the group are on, and
	 * the group is one MCP may have.
	 *
	 * @param string $group Group.
	 */
	public static function offered_to_mcp( string $group ): bool {
		return in_array( $group, self::MCP_GROUPS, true ) && self::enabled( self::MCP ) && self::enabled( $group );
	}

	/**
	 * Whether any tool group is switched on. The MCP switch alone turns no tool on.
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
			if ( ! in_array( $group, self::SWITCHES, true ) ) {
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
		foreach ( self::SWITCHES as $group ) {
			$on = $changes[ $group ] ?? self::enabled( $group );
			if ( $on ) {
				$next[ $group ] = '1';
			}
		}

		if ( self::stored() === $next ) {
			return;
		}

		update_option( self::OPTION, $next, false );
		foreach ( self::SWITCHES as $group ) {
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
		foreach ( self::SWITCHES as $group ) {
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
		foreach ( self::SWITCHES as $group ) {
			if ( self::enabled( $group ) ) {
				$stored[ $group ] = '1';
			}
		}

		return $stored;
	}
}
