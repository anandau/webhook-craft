<?php
/**
 * The update-draft-flow tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use Throwable;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;
use WP_Error;

/**
 * `webhook-craft/update-draft-flow`: replaces a flow's draft, renames it, or both, with the
 * lock version the agent read (ADR-0030).
 *
 * - The candidate has no destination; the destination of the current draft, or else of the
 *   published revision, is kept as it is. So an agent never sees or changes where a flow
 *   sends.
 * - A candidate holding `[withheld]` is refused, so a value the agent was not shown is never
 *   overwritten with the placeholder.
 * - Only the draft and the name change: the published revision and the enabled state do not,
 *   so a live flow keeps sending its published revision.
 * - A stale lock version is refused (`webhook_craft_flow_conflict`) and nothing is written.
 */
final class UpdateDraftFlow extends DraftAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'update-draft-flow';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Change a flow draft', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Replaces the draft of a Webhook Craft flow (JSON text without a destination), renames the flow, or both. Needs the lock_version from get-flow. The flow keeps its destination, its published revision and whether it is enabled: what it sends does not change until a person publishes the draft. Returns the flow and the draft\'s issues.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'id'              => self::id_schema(),
				'lock_version'    => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => __( 'The lock version read with get-flow.', 'webhook-craft' ),
				),
				'definition_json' => self::definition_schema(),
				'name'            => self::name_schema(),
			),
			array( 'id', 'lock_version' )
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
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$id   = $this->target( $input );
		$lock = is_int( $input['lock_version'] ?? null ) ? $input['lock_version'] : -1;
		$name = is_string( $input['name'] ?? null ) ? $input['name'] : null;
		$json = is_string( $input['definition_json'] ?? null ) ? $input['definition_json'] : null;
		if ( null === $name && null === $json ) {
			return AgentError::of( 'webhook_craft_nothing_to_update', 400 );
		}

		$candidate = null === $json ? null : self::candidate( $json );
		if ( $candidate instanceof WP_Error ) {
			return $candidate;
		}

		$user = get_current_user_id();
		try {
			$flow = null === $id ? null : $services->flows->find( $id );
			if ( null === $flow ) {
				return AgentError::of( 'webhook_craft_flow_not_found', 404 );
			}
			if ( $flow->lock_version !== $lock ) {
				return AgentError::of( 'webhook_craft_flow_conflict', 409 );
			}

			$revision = null === $flow->active_revision_id ? null : $services->flows->active_revision( $flow );
			$text     = $flow->has_draft ? $services->flows->draft( $flow ) : ( null === $revision ? null : $services->flows->definition( $revision ) );
			$current  = null === $text ? null : StrictJsonDecoder::for_configuration()->decode( $text );
			$issues   = array();
			if ( null === $candidate ) {
				$saved = $services->flows->rename( $flow->id, (string) $name, $lock, $user );
				$kept  = null !== $current && DefinitionView::destination( $current )['configured'];
			} else {
				$merged = DefinitionView::with_destination( $candidate, $current );
				$draft  = JsonSerializer::for_configuration()->serialize( $merged );
				$issues = $services->lifecycle->issues( $draft );
				$saved  = $services->lifecycle->save_draft( $flow->id, $draft, $lock, $user, $name );
				$kept   = DefinitionView::destination( $merged )['configured'];
			}
		} catch ( Throwable $failure ) {
			return AgentError::from( $failure );
		}

		return self::summary( $saved, $revision ) + array(
			'destination_configured' => $kept,
			'issues'                 => OutputPolicy::issues( $issues ),
		);
	}
}
