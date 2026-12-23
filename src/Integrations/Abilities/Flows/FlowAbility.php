<?php
/**
 * Base of the flow tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use WP_Error;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityInterface;
use WPVibes\WebhookCraft\Rest\RestResponse;

/**
 * Groups 2 and 3 (docs/PHASE_6_PLAN.md D78, D79): reading flows, and writing drafts. Each tool
 * needs `webhook_craft_manage_flows` (D80), the same capability as the flow screens. The flow
 * a call names is its audit target.
 */
abstract class FlowAbility implements AbilityInterface {

	/**
	 * Managing flows.
	 */
	public function capability(): string {
		return Capabilities::MANAGE_FLOWS;
	}

	/**
	 * Reads only, changes nothing, and can be repeated; the draft tools say otherwise.
	 *
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
	}

	/**
	 * The flow named in the input.
	 *
	 * @param array<string, mixed>          $input  Input.
	 * @param array<string, mixed>|WP_Error $result Result.
	 */
	public function target( array $input, array|WP_Error|null $result = null ): ?int {
		return is_int( $input['id'] ?? null ) && $input['id'] > 0 ? $input['id'] : null;
	}

	/**
	 * A flow's summary for agents: no definition, destination or secret.
	 *
	 * @param FlowRecord          $flow     Flow.
	 * @param RevisionRecord|null $revision Its active revision.
	 * @return array<string, mixed>
	 */
	protected static function summary( FlowRecord $flow, ?RevisionRecord $revision ): array {
		return array(
			'id'           => $flow->id,
			'name'         => $flow->name,
			'enabled'      => $flow->enabled,
			'has_draft'    => $flow->has_draft,
			'lock_version' => $flow->lock_version,
			'trigger_id'   => $revision?->trigger_id,
			'revision_no'  => $revision?->revision_no,
			'created_at'   => RestResponse::time( $flow->created_at ),
			'updated_at'   => RestResponse::time( $flow->updated_at ),
		);
	}

	/**
	 * The schema of a flow summary.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function summary_schema(): array {
		return array(
			'id'           => array( 'type' => 'integer' ),
			'name'         => array( 'type' => 'string' ),
			'enabled'      => array( 'type' => 'boolean' ),
			'has_draft'    => array( 'type' => 'boolean' ),
			'lock_version' => array( 'type' => 'integer' ),
			'trigger_id'   => array( 'type' => array( 'string', 'null' ) ),
			'revision_no'  => array( 'type' => array( 'integer', 'null' ) ),
			'created_at'   => array( 'type' => 'string' ),
			'updated_at'   => array( 'type' => 'string' ),
		);
	}

	/**
	 * A flow ID input.
	 *
	 * @return array<string, mixed>
	 */
	protected static function id_schema(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'Flow ID.', 'webhook-craft' ),
		);
	}
}
