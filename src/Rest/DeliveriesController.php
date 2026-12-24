<?php
/**
 * The delivery routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Application\Execution\FrozenRequest;
use WPVibes\WebhookCraft\Application\Preview\PreviewFlow;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AttemptSummary;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySummary;

/**
 * Delivery history, cancel, replay and test sends (ARCHITECTURE.md §13, §14.3; D37, D38;
 * ADR-0021).
 *
 * - History holds identifiers, states, codes and times. The detail adds the request's method,
 *   masked URL, header names and body size; never a header value, the body, the idempotency
 *   key or a secret (reveal is Phase 5, D38).
 * - Cancel, replay and test sends need `confirm: true`. A replay or a test send is queued and
 *   answered with 202; the worker sends it through the send gate. A test send may name the
 *   published revision that was confirmed (`revision_id`); a different one is a 409.
 * - A replay also sends `expected_replays`, the detail's `replay.count`: a replay written since
 *   is a 409 conflict, never a second send (D41).
 */
final class DeliveriesController {

	/**
	 * Constructor.
	 *
	 * @param RestServices $services Services.
	 */
	public function __construct( private readonly RestServices $services ) {
	}

	/**
	 * `GET /deliveries`: one page, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$flow     = $request->get_param( 'flow_id' );
		$status   = $request->get_param( 'status' );
		$kind     = $request->get_param( 'kind' );
		$page     = $request->get_param( 'page' );
		$per_page = $request->get_param( 'per_page' );
		$page     = is_int( $page ) ? $page : 1;
		$per_page = is_int( $per_page ) ? $per_page : 20;

		list( $summaries, $total ) = $this->services->history->page(
			is_int( $flow ) ? $flow : null,
			is_string( $status ) && '' !== $status ? $status : null,
			'test' === $kind ? true : ( 'live' === $kind ? false : null ),
			$page,
			$per_page
		);

		return RestResponse::paged( array_map( array( self::class, 'summary' ), $summaries ), $total, $page, $per_page );
	}

	/**
	 * `GET /deliveries/{id}`: the redacted detail, its attempts and whether it can be replayed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'id' );
		$summary  = $this->services->history->summary( $id );
		$delivery = $this->services->deliveries->find( $id );
		if ( null === $summary || null === $delivery ) {
			return RestResponse::error( 'webhook_craft_delivery_not_found', 404 );
		}

		$detail = self::summary( $summary );

		$detail['revision_id'] = $delivery->revision_id;
		$detail['event_uuid']  = $delivery->event_uuid;
		$detail['has_request'] = $delivery->has_request;
		$detail['retry_mode']  = $delivery->retry_mode;
		$detail['flow_name']   = $this->services->flows->find( $delivery->flow_id )?->name;
		$detail['request']     = $this->request( $delivery );
		$detail['attempts']    = array_map( array( self::class, 'attempt' ), $this->services->history->attempts( $id ) );
		$detail['replay']      = array(
			'blocker'      => $this->services->actions->blocker( $delivery ),
			'default_mode' => null,
			// Sent back as `expected_replays` to replay it (D41).
			'count'        => $delivery->is_test ? 0 : $this->services->deliveries->replays( $delivery ),
		);
		if ( null !== $detail['request'] && null === $detail['replay']['blocker'] ) {
			$detail['replay']['default_mode'] = $detail['request']['idempotency_header'] ? 'preserve' : 'new';
		}

		return new WP_REST_Response( $detail );
	}

	/**
	 * `POST /deliveries/{id}/reveal`: the frozen request with its values, for a user who may
	 * view logs and sensitive data (D38, ADR-0028). Each reveal is audited first. Credentials
	 * are never part of a frozen request: only the authentication type is shown. The response
	 * must not be cached.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function reveal( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return RestResponse::error( 'webhook_craft_confirmation_required', 400 );
		}

		$delivery = $this->services->deliveries->find( (int) $request->get_param( 'id' ) );
		if ( null === $delivery ) {
			return RestResponse::error( 'webhook_craft_delivery_not_found', 404 );
		}

		$stored = FrozenRequest::decode( $this->services->deliveries->reveal( $delivery, get_current_user_id() ) );
		$body   = $stored->body;
		$text   = null === $body || 1 === preg_match( '//u', $body );

		$response = new WP_REST_Response(
			array(
				'id'             => $delivery->id,
				'method'         => $stored->method,
				'url'            => $stored->url,
				'headers'        => array_map(
					static fn ( array $header ): array => array(
						'name'  => $header[0],
						'value' => $header[1],
					),
					$stored->headers
				),
				'content_type'   => $stored->content_type,
				'body'           => $text ? $body : null,
				'body_bytes'     => null === $body ? null : strlen( $body ),
				'authentication' => $stored->authentication,
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * `POST /deliveries/{id}/cancel`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function cancel( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return RestResponse::error( 'webhook_craft_confirmation_required', 400 );
		}

		$id = (int) $request->get_param( 'id' );
		$this->services->actions->cancel( $id );

		// Built from what was written (ADR-0019 §5).
		return new WP_REST_Response(
			array(
				'id'              => $id,
				'status'          => DeliveryRecord::CANCELLED,
				'last_error_code' => 'webhook_craft_cancelled_by_admin',
			)
		);
	}

	/**
	 * `POST /deliveries/{id}/replay`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function replay( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return RestResponse::error( 'webhook_craft_confirmation_required', 400 );
		}

		$mode   = $request->get_param( 'mode' );
		$replay = $this->services->actions->replay( (int) $request->get_param( 'id' ), is_string( $mode ) ? $mode : null, (int) $request->get_param( 'expected_replays' ) );

		return new WP_REST_Response( self::queued( $replay ), 202 );
	}

	/**
	 * `POST /test-deliveries`: a test send of a flow's published revision (D37).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function test( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return RestResponse::error( 'webhook_craft_confirmation_required', 400 );
		}

		$flow = $this->services->flows->find( (int) $request->get_param( 'flow_id' ) );
		if ( null === $flow ) {
			return RestResponse::error( 'webhook_craft_flow_not_found', 404 );
		}

		// The confirmation named a published revision: if another one has been published since,
		// nothing is queued and the administrator confirms again. The revision sent is the one
		// on this record, so a later publication cannot change it either.
		$confirmed = $request->get_param( 'revision_id' );
		if ( null !== $confirmed && $confirmed !== $flow->active_revision_id ) {
			return RestResponse::error( 'webhook_craft_revision_changed', 409 );
		}

		// A synthetic sample unless the caller chose one; a record only if they may read it.
		if ( null === $request->get_param( 'sample' ) ) {
			$trigger = null === $flow->active_revision_id ? null : $this->services->flows->active_revision( $flow )->trigger_id;
			$first   = null === $trigger ? null : array_key_first( $this->services->samples[ $trigger ] ?? array() );
			$sample  = null === $first ? null : SampleReference::fixture( $first );
		} else {
			$sample = PreviewController::sample( $request );
			if ( $sample instanceof WP_Error ) {
				return $sample;
			}
		}

		if ( null === $sample ) {
			return RestResponse::error( null === $flow->active_revision_id ? 'webhook_craft_flow_not_published' : 'webhook_craft_sample_unavailable', null === $flow->active_revision_id ? 409 : 404 );
		}

		return new WP_REST_Response( self::queued( $this->services->tests->queue( $flow, $sample ) ), 202 );
	}

	/**
	 * A queued delivery, as written.
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @return array<string, mixed>
	 */
	private static function queued( DeliveryRecord $delivery ): array {
		return array(
			'id'          => $delivery->id,
			'uuid'        => $delivery->uuid,
			'flow_id'     => $delivery->flow_id,
			'status'      => $delivery->status,
			'is_test'     => $delivery->is_test,
			'parent_id'   => $delivery->parent_id,
			'replay_mode' => $delivery->replay_mode,
			'created_at'  => RestResponse::time( $delivery->created_at ),
		);
	}

	/**
	 * The request without values: method, masked URL, header names, body size. Null when no
	 * request is stored or it cannot be read.
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @return array<string, mixed>|null
	 */
	private function request( DeliveryRecord $delivery ): ?array {
		if ( ! $delivery->has_request ) {
			return null;
		}

		try {
			$stored = FrozenRequest::decode( $this->services->deliveries->request( $delivery ) );
		} catch ( Throwable ) {
			return null;
		}

		return array(
			'method'             => $stored->method,
			'url_masked'         => PreviewFlow::mask( $stored->url ),
			'header_names'       => array_map( static fn ( array $header ): string => $header[0], $stored->headers ),
			'content_type'       => $stored->content_type,
			'body_bytes'         => null === $stored->body ? null : strlen( $stored->body ),
			'authentication'     => $stored->authentication,
			'timeout'            => $stored->timeout_seconds,
			'idempotency_header' => null !== $stored->idempotency_header,
		);
	}

	/**
	 * A delivery summary.
	 *
	 * @param DeliverySummary $summary Summary.
	 * @return array<string, mixed>
	 */
	private static function summary( DeliverySummary $summary ): array {
		return array(
			'id'               => $summary->id,
			'uuid'             => $summary->uuid,
			'flow_id'          => $summary->flow_id,
			'trigger_id'       => $summary->trigger_id,
			'source'           => null === $summary->source_type ? null : array(
				'type' => $summary->source_type,
				'id'   => $summary->source_id,
			),
			'status'           => $summary->status,
			'is_test'          => $summary->is_test,
			'attempt_count'    => $summary->attempt_count,
			'max_attempts'     => $summary->max_attempts,
			'last_http_status' => $summary->last_http_status,
			'last_error_code'  => $summary->last_error_code,
			'parent_id'        => $summary->parent_id,
			'replay_mode'      => $summary->replay_mode,
			'created_at'       => RestResponse::time( $summary->created_at ),
			'next_attempt_at'  => RestResponse::time( $summary->next_attempt_at ),
			'terminal_at'      => RestResponse::time( $summary->terminal_at ),
		);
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
