<?php
/**
 * The diagnose-delivery tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Logs;

use Throwable;
use WP_Error;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AttemptSummary;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySummary;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestResponse;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/diagnose-delivery`: one delivery's state, attempts and the findings that
 * follow from them, worked out by fixed rules, with no model call (ADR-0030):
 *
 * - The findings are stable codes, such as `webhook_craft_diagnosis_receiver_rejected` for a
 *   4xx answer. The same delivery always gives the same findings.
 * - Whether it could be replayed is the replay check's code, shown for information: the tool
 *   replays nothing, and an agent cannot replay.
 * - No request, response, URL, header, source record or data subject is included.
 */
final class DiagnoseDelivery extends LogAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'diagnose-delivery';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Explain a webhook delivery', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Explains one Webhook Craft delivery: its state, each attempt\'s time, outcome, HTTP status and error code, and findings as stable codes worked out by fixed rules (for example webhook_craft_diagnosis_receiver_rejected for a 4xx answer). Never includes a request or response, address, header or customer data, and replays nothing.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Delivery ID.', 'webhook-craft' ),
				),
			),
			array( 'id' )
		);
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		$time = array( 'type' => array( 'string', 'null' ) );

		return Schemas::output(
			self::summary_schema() + array(
				'retry_mode'     => array( 'type' => 'string' ),
				'has_request'    => array( 'type' => 'boolean' ),
				'replay_blocker' => array( 'type' => array( 'string', 'null' ) ),
				'attempts'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'attempt_no'  => array( 'type' => 'integer' ),
							'started_at'  => array( 'type' => 'string' ),
							'finished_at' => $time,
							'outcome'     => array( 'type' => 'string' ),
							'http_status' => array( 'type' => array( 'integer', 'null' ) ),
							'duration_ms' => array( 'type' => array( 'integer', 'null' ) ),
							'error_code'  => array( 'type' => array( 'string', 'null' ) ),
						),
					),
				),
				'findings'       => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$id = $this->target( $input );

		try {
			$summary  = null === $id ? null : $services->history->summary( $id );
			$delivery = null === $id ? null : $services->deliveries->find( $id );
			if ( null === $summary || null === $delivery ) {
				return AgentError::of( 'webhook_craft_delivery_not_found', 404 );
			}

			$attempts = $services->history->attempts( $summary->id );
			$blocker  = $services->actions->blocker( $delivery );
		} catch ( Throwable $failure ) {
			return AgentError::from( $failure );
		}

		return self::summary( $summary ) + array(
			'retry_mode'     => $delivery->retry_mode,
			'has_request'    => $delivery->has_request,
			'replay_blocker' => $blocker,
			'attempts'       => array_map( array( self::class, 'attempt' ), $attempts ),
			'findings'       => self::findings( $summary, $delivery->has_request, $blocker ),
		);
	}

	/**
	 * The findings, in a fixed order.
	 *
	 * @param DeliverySummary $summary     Delivery.
	 * @param bool            $has_request Whether its frozen request is kept.
	 * @param string|null     $blocker     Why it cannot be replayed, or null.
	 * @return list<string>
	 */
	public static function findings( DeliverySummary $summary, bool $has_request, ?string $blocker ): array {
		$findings = array();
		$status   = $summary->status;
		$http     = $summary->last_http_status;

		$by_status = array(
			DeliveryRecord::DELIVERED          => 'webhook_craft_diagnosis_delivered',
			DeliveryRecord::QUEUED             => 'webhook_craft_diagnosis_waiting',
			DeliveryRecord::RETRY_WAIT         => 'webhook_craft_diagnosis_retry_scheduled',
			DeliveryRecord::SENDING            => 'webhook_craft_diagnosis_sending',
			DeliveryRecord::FAILED             => 'webhook_craft_diagnosis_failed',
			DeliveryRecord::UNKNOWN            => 'webhook_craft_diagnosis_outcome_unknown',
			DeliveryRecord::BLOCKED            => 'webhook_craft_diagnosis_blocked',
			DeliveryRecord::CANCELLED          => 'webhook_craft_diagnosis_cancelled',
			DeliveryRecord::PREPARATION_FAILED => 'webhook_craft_diagnosis_preparation_failed',
		);
		if ( isset( $by_status[ $status ] ) ) {
			$findings[] = $by_status[ $status ];
		}

		if ( null !== $http && $http >= 400 && $http < 500 ) {
			$findings[] = 'webhook_craft_diagnosis_receiver_rejected';
		} elseif ( null !== $http && $http >= 500 && $http < 600 ) {
			$findings[] = 'webhook_craft_diagnosis_receiver_error';
		} elseif ( null === $http && null !== $summary->last_error_code && $summary->attempt_count > 0 ) {
			$findings[] = 'webhook_craft_diagnosis_no_response';
		}

		if ( DeliveryRecord::FAILED === $status && $summary->attempt_count >= $summary->max_attempts ) {
			$findings[] = 'webhook_craft_diagnosis_attempts_exhausted';
		}

		if ( $summary->is_test ) {
			$findings[] = 'webhook_craft_diagnosis_test_send';
		}

		if ( null !== $summary->parent_id ) {
			$findings[] = 'webhook_craft_diagnosis_replay';
		}

		if ( ! $has_request ) {
			$findings[] = 'webhook_craft_diagnosis_request_erased';
		}

		if ( 'webhook_craft_flow_disabled' === $blocker ) {
			$findings[] = 'webhook_craft_diagnosis_flow_disabled';
		} elseif ( 'webhook_craft_credential_unavailable' === $blocker ) {
			$findings[] = 'webhook_craft_diagnosis_credential_unavailable';
		}

		return $findings;
	}

	/**
	 * An attempt.
	 *
	 * @param AttemptSummary $attempt Attempt.
	 * @return array<string, mixed>
	 */
	private static function attempt( AttemptSummary $attempt ): array {
		return array(
			'attempt_no'  => $attempt->attempt_no,
			'started_at'  => RestResponse::time( $attempt->started_at ),
			'finished_at' => RestResponse::time( $attempt->finished_at ),
			'outcome'     => $attempt->outcome,
			'http_status' => $attempt->http_status,
			'duration_ms' => $attempt->duration_ms,
			'error_code'  => $attempt->error_code,
		);
	}
}
