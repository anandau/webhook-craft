<?php
/**
 * Base of the delivery log tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Logs;

use WP_Error;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySummary;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityInterface;
use WPVibes\WebhookCraft\Rest\RestResponse;

/**
 * Group 4 (docs/PHASE_6_PLAN.md D79, D80): delivery logs. Each tool needs
 * `webhook_craft_view_logs` and the logs switch. Answers hold states, times, attempt counts,
 * HTTP status codes and error codes only: never a request or response body, URL, header,
 * source record or data subject (ADR-0030). A delivery whose request was erased (ADR-0028)
 * shows no more than any other.
 */
abstract class LogAbility implements AbilityInterface {

	/**
	 * Delivery logs.
	 */
	public function group(): string {
		return AgentSettings::LOGS;
	}

	/**
	 * Viewing logs.
	 */
	public function capability(): string {
		return Capabilities::VIEW_LOGS;
	}

	/**
	 * Reads only, changes nothing, and can be repeated.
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
	 * The delivery named in the input.
	 *
	 * @param array<string, mixed>          $input  Input.
	 * @param array<string, mixed>|WP_Error $result Result.
	 */
	public function target( array $input, array|WP_Error|null $result = null ): ?int {
		return is_int( $input['id'] ?? null ) && $input['id'] > 0 ? $input['id'] : null;
	}

	/**
	 * A delivery's summary for agents.
	 *
	 * @param DeliverySummary $summary Summary.
	 * @return array<string, mixed>
	 */
	protected static function summary( DeliverySummary $summary ): array {
		return array(
			'id'               => $summary->id,
			'flow_id'          => $summary->flow_id,
			'trigger_id'       => $summary->trigger_id,
			'status'           => $summary->status,
			'is_test'          => $summary->is_test,
			'is_replay'        => null !== $summary->parent_id,
			'attempt_count'    => $summary->attempt_count,
			'max_attempts'     => $summary->max_attempts,
			'last_http_status' => $summary->last_http_status,
			'last_error_code'  => $summary->last_error_code,
			'created_at'       => RestResponse::time( $summary->created_at ),
			'next_attempt_at'  => RestResponse::time( $summary->next_attempt_at ),
			'terminal_at'      => RestResponse::time( $summary->terminal_at ),
		);
	}

	/**
	 * The schema of a delivery summary.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function summary_schema(): array {
		$time = array( 'type' => array( 'string', 'null' ) );

		return array(
			'id'               => array( 'type' => 'integer' ),
			'flow_id'          => array( 'type' => 'integer' ),
			'trigger_id'       => array( 'type' => 'string' ),
			'status'           => array( 'type' => 'string' ),
			'is_test'          => array( 'type' => 'boolean' ),
			'is_replay'        => array( 'type' => 'boolean' ),
			'attempt_count'    => array( 'type' => 'integer' ),
			'max_attempts'     => array( 'type' => 'integer' ),
			'last_http_status' => array( 'type' => array( 'integer', 'null' ) ),
			'last_error_code'  => array( 'type' => array( 'string', 'null' ) ),
			'created_at'       => array( 'type' => 'string' ),
			'next_attempt_at'  => $time,
			'terminal_at'      => $time,
		);
	}
}
