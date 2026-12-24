<?php
/**
 * The create-draft-flow tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use Throwable;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;
use WP_Error;

/**
 * `webhook-craft/create-draft-flow`: a new flow, disabled and unpublished, with no destination
 * and no credential, and optionally a draft definition (ADR-0030). The new flow is the audit
 * target. If the draft cannot be saved, the new flow is removed again, so a failed call
 * leaves nothing behind.
 */
final class CreateDraftFlow extends DraftAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'create-draft-flow';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Create a draft flow', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Creates a new Webhook Craft flow as a disabled draft, optionally with a draft definition (JSON text) that has no destination. The flow cannot send anything: a person must add the destination, publish and enable it. Returns the flow and the issues the editor would show.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'name'            => self::name_schema(),
				'definition_json' => self::definition_schema(),
			),
			array( 'name' )
		);
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return self::answer_schema();
	}

	/**
	 * The flow created.
	 *
	 * @param array<string, mixed>          $input  Input.
	 * @param array<string, mixed>|WP_Error $result Result.
	 */
	public function target( array $input, array|WP_Error|null $result = null ): ?int {
		return is_array( $result ) && is_int( $result['id'] ?? null ) ? $result['id'] : null;
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$name      = is_string( $input['name'] ?? null ) ? $input['name'] : '';
		$candidate = null;
		if ( is_string( $input['definition_json'] ?? null ) ) {
			$candidate = self::candidate( $input['definition_json'] );
			if ( $candidate instanceof WP_Error ) {
				return $candidate;
			}
		}

		$user = get_current_user_id();
		try {
			$flow = $services->flows->create( $name, $user );
		} catch ( Throwable $failure ) {
			return AgentError::from( $failure );
		}

		$issues = array();
		if ( null !== $candidate ) {
			$text = JsonSerializer::for_configuration()->serialize( $candidate );
			try {
				$issues = $services->lifecycle->issues( $text );
				$flow   = $services->lifecycle->save_draft( $flow->id, $text, $flow->lock_version, $user );
			} catch ( Throwable $failure ) {
				try {
					$services->flows->delete( $flow->id, $flow->lock_version, $user );
				} catch ( Throwable ) {
					// The empty, disabled flow stays; it cannot send anything.
					return AgentError::from( $failure );
				}

				return AgentError::from( $failure );
			}
		}

		return self::summary( $flow, null ) + array(
			'destination_configured' => false,
			'issues'                 => OutputPolicy::issues( $issues ),
		);
	}
}
