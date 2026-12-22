<?php
/**
 * Base of the discovery tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityInterface;

/**
 * Group 1 (docs/PHASE_6_PLAN.md D79): discovery, validation, local transform and synthetic
 * preview. Each needs `webhook_craft_manage_flows` (D80), reads the catalog or caller-supplied
 * JSON only, and never reads a site record, writes or sends.
 */
abstract class DiscoveryAbility implements AbilityInterface {

	/**
	 * The discovery group.
	 */
	public function group(): string {
		return AgentSettings::DISCOVERY;
	}

	/**
	 * Managing flows.
	 */
	public function capability(): string {
		return Capabilities::MANAGE_FLOWS;
	}
}
