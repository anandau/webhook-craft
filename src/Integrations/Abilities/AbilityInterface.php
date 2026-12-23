<?php
/**
 * One agent tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities;

use WP_Error;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * An agent tool registered with the WordPress Abilities API (ADR-0029). It describes itself
 * and calls one shared application service; the runner checks permission, counts the call
 * and audits it around execute().
 */
interface AbilityInterface {

	/**
	 * Name below the `webhook-craft/` namespace, such as `list-triggers`.
	 *
	 * @return lowercase-string&non-falsy-string
	 */
	public function name(): string;

	/**
	 * Group whose switch turns the tool on (AgentSettings).
	 */
	public function group(): string;

	/**
	 * Capability the user needs.
	 */
	public function capability(): string;

	/**
	 * Translated label.
	 */
	public function label(): string;

	/**
	 * Translated description, for agents and people.
	 */
	public function description(): string;

	/**
	 * JSON Schema of the input; core validates the input against it before plugin code runs.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array;

	/**
	 * JSON Schema of the output; core validates the output against it.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array;

	/**
	 * Runs the tool. It reads no site record, writes nothing and sends nothing.
	 *
	 * @param array<string, mixed> $input    Input, already valid for input_schema().
	 * @param RestServices         $services Shared services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error;
}
