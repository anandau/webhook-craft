<?php
/**
 * Base of the draft tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use WP_Error;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;

/**
 * Group 3 (docs/PHASE_6_PLAN.md D78–D80): drafts only. A draft tool writes a flow's draft and
 * name, and nothing else: never the destination or a credential, the published revision, or
 * the enabled state, so what a live flow sends cannot change until a person publishes
 * (ADR-0030). Drafts are offered to REST only, never to MCP (D79).
 */
abstract class DraftAbility extends FlowAbility {

	/**
	 * Writing drafts.
	 */
	public function group(): string {
		return AgentSettings::DRAFTS;
	}

	/**
	 * Writes a draft, removes nothing; repeating it is not the same call (the lock version
	 * moves on).
	 *
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => false,
		);
	}

	/**
	 * The definition input.
	 *
	 * @return array<string, mixed>
	 */
	protected static function definition_schema(): array {
		return Schemas::json_text( __( 'The draft definition as JSON text, without a destination: the trigger, conditions, payload and delivery settings. A person adds or keeps the destination.', 'webhook-craft' ) );
	}

	/**
	 * The name input.
	 *
	 * @return array<string, mixed>
	 */
	protected static function name_schema(): array {
		return array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 200,
			'description' => __( 'Flow name.', 'webhook-craft' ),
		);
	}

	/**
	 * A candidate an agent may write, or the refusal.
	 *
	 * @param string $json Candidate JSON text.
	 */
	protected static function candidate( string $json ): DataValue|WP_Error {
		try {
			$candidate = StrictJsonDecoder::for_configuration()->decode( $json );
		} catch ( JsonDecodeException ) {
			return AgentError::of( 'webhook_craft_definition_unreadable', 400 );
		}

		$refusal = DefinitionView::refusal( $candidate );

		return null === $refusal ? $candidate : AgentError::of( $refusal, 400 );
	}

	/**
	 * The schema of a draft tool's answer.
	 *
	 * @return array<string, mixed>
	 */
	protected static function answer_schema(): array {
		return Schemas::output(
			self::summary_schema() + array(
				'destination_configured' => array( 'type' => 'boolean' ),
				'issues'                 => Schemas::errors(),
			)
		);
	}
}
