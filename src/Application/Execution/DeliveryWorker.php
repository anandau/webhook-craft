<?php
/**
 * Delivery worker.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use Throwable;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Engine\Request\HeaderPolicy;
use WPVibes\WebhookCraft\Engine\Request\UrlPolicy;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AttemptOutcome;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Claim;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * Runs one attempt of one delivery (ARCHITECTURE.md §11.2 steps 4–5; ADR-0017).
 *
 * 1. The delivery must be waiting and due, the site allowed to send (D23), its flow enabled
 *    and its credential active. A disabled or deleted flow cancels the delivery and a
 *    missing or revoked credential blocks it, both without an attempt. A test send (D37)
 *    needs its flow not deleted, enabled or not.
 * 2. It is claimed: one worker wins, with a lease token and a new attempt row, committed
 *    before any network call.
 * 3. Just before sending, the flow, the endpoint policy and the credential are checked
 *    again, and the credential's current secret is read. The request is decoded strictly
 *    (`FrozenRequest::decode`), and the delivery's credential must be the one, of the type,
 *    the encrypted request was frozen with: a plaintext column changed to another credential
 *    or to none blocks the delivery unsent.
 * 4. The transport sends the frozen bytes with the delivery and event IDs, the idempotency
 *    key when the receiver asserted support, and the authentication header.
 * 5. The result is classified and written under the lease token; a retry is scheduled after
 *    its due time is stored.
 *
 * A decrypted request that fails strict decoding is blocked: it could never have been
 * planned. Any other failure before the transport is reached is a request proven not sent,
 * retried while attempts remain. Once the transport was called, only its result counts. If
 * the final write fails, the lease expires and the watchdog marks the delivery `unknown`.
 */
final class DeliveryWorker {

	public const HOOK = 'webhook_craft_deliver';

	/**
	 * Lease length: longer than the longest request (30 s) plus the work around it.
	 */
	public const LEASE_SECONDS = 120;

	/**
	 * Constructor.
	 *
	 * @param DeliveryRepository   $deliveries  Outbox rows and their requests.
	 * @param DeliveryQueue        $queue       Claims and state changes.
	 * @param FlowRepository       $flows       Flows.
	 * @param CredentialRepository $credentials Credentials.
	 * @param TransportInterface   $transport   Transport.
	 * @param SendGateInterface    $gate        Whether the site may send.
	 * @param ResponseClassifier   $classifier  Outcome rules.
	 * @param SchedulerInterface   $scheduler   Schedules retries.
	 * @param ClockInterface       $clock       Clock.
	 * @param DispatchHealth       $health      Records lost leases and scheduling failures.
	 */
	public function __construct(
		private readonly DeliveryRepository $deliveries,
		private readonly DeliveryQueue $queue,
		private readonly FlowRepository $flows,
		private readonly CredentialRepository $credentials,
		private readonly TransportInterface $transport,
		private readonly SendGateInterface $gate,
		private readonly ResponseClassifier $classifier,
		private readonly SchedulerInterface $scheduler,
		private readonly ClockInterface $clock,
		private readonly DispatchHealth $health
	) {
	}

	/**
	 * Runs the next attempt of a delivery, if it is due and this worker wins the claim.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @throws Throwable When reading or writing the delivery fails; its lease then expires.
	 */
	public function run( int $delivery_id ): void {
		$delivery = $this->deliveries->find( $delivery_id );
		if ( null === $delivery || ( DeliveryRecord::QUEUED !== $delivery->status && DeliveryRecord::RETRY_WAIT !== $delivery->status ) ) {
			return;
		}

		if ( ! $this->gate->allows() ) {
			return;
		}

		if ( ! $this->flow_enabled( $delivery ) ) {
			$this->queue->close_waiting( $delivery->id, DeliveryRecord::CANCELLED, 'webhook_craft_flow_disabled' );

			return;
		}

		$credential = null;
		if ( null !== $delivery->credential_id ) {
			$credential = $this->credentials->find( $delivery->credential_id );
			if ( null === $credential || ! $credential->is_active() ) {
				$this->queue->close_waiting( $delivery->id, DeliveryRecord::BLOCKED, 'webhook_craft_credential_unavailable' );

				return;
			}
		}

		$claim = $this->queue->claim( $delivery->id, self::LEASE_SECONDS );
		if ( null === $claim ) {
			return;
		}

		$stored  = null;
		$request = null;
		$outcome = null;
		try {
			$json = $this->deliveries->request( $delivery );
			try {
				$stored = FrozenRequest::decode( $json );
			} catch ( \RuntimeException $e ) {
				// Decrypted but malformed: it could never have been planned, so it is never sent.
				// Unlike an unreadable cipher (a missing key), retrying cannot help.
				$outcome = new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, self::code( $e ) );
			}

			if ( null !== $stored ) {
				$outcome = $this->blocked( $delivery, $stored, $credential );
				if ( null === $outcome ) {
					$request = $this->outbound( $delivery, $stored, $credential );
				}
			}
		} catch ( PersistenceException $e ) {
			$outcome = 'webhook_craft_request_not_found' === $e->getMessage()
				// Erased after it was claimed (D68): nothing is left to send, now or later.
				? new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, 'webhook_craft_delivery_request_erased' )
				: $this->classifier->classify( TransportResult::not_sent( self::code( $e ), 0 ), $delivery->retry_mode, null !== $stored && null !== $stored->idempotency_header, $claim->attempt_no, $delivery->max_attempts, $this->clock->now() );
		} catch ( Throwable $e ) {
			$outcome = $this->classifier->classify( TransportResult::not_sent( self::code( $e ), 0 ), $delivery->retry_mode, null !== $stored && null !== $stored->idempotency_header, $claim->attempt_no, $delivery->max_attempts, $this->clock->now() );
		}

		if ( null !== $outcome || null === $stored || null === $request ) {
			$this->finish( $claim, $outcome ?? new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, 'webhook_craft_send_preparation_failed' ) );

			return;
		}

		try {
			$result = $this->transport->send( $request );
		} catch ( Throwable ) {
			// The contract forbids throwing for network outcomes; whatever happened, the
			// request may have left.
			$result = TransportResult::unknown( 'webhook_craft_transport_error', 0 );
		}

		$this->finish( $claim, $this->classifier->classify( $result, $delivery->retry_mode, null !== $stored->idempotency_header, $claim->attempt_no, $delivery->max_attempts, $this->clock->now() ) );
	}

	/**
	 * Why a claimed delivery must not be sent after all, or null: its flow was disabled, its
	 * credential is not the one its request was frozen with, its destination no longer passes
	 * the endpoint policy, or its credential was revoked.
	 *
	 * @param DeliveryRecord        $delivery   Delivery.
	 * @param StoredRequest         $stored     Its request.
	 * @param CredentialRecord|null $credential Its credential.
	 * @throws Throwable When a read fails.
	 */
	private function blocked( DeliveryRecord $delivery, StoredRequest $stored, ?CredentialRecord $credential ): ?AttemptOutcome {
		if ( ! $this->flow_enabled( $delivery ) ) {
			return new AttemptOutcome( DeliveryRecord::CANCELLED, AttemptOutcome::CANCELLED, null, 'webhook_craft_flow_disabled' );
		}

		// The plaintext credential column must name the credential the encrypted request was
		// frozen with, of the frozen type; a request frozen without authentication has none.
		$type = null === $credential ? 'none' : $credential->type->value;
		if ( $stored->credential_id !== $delivery->credential_id || $stored->authentication !== $type ) {
			return new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, 'webhook_craft_credential_mismatch' );
		}

		$violation = UrlPolicy::violation( $stored->url );
		if ( null !== $violation ) {
			return new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, $violation );
		}

		if ( null !== $credential ) {
			$current = $this->credentials->find( $credential->id );
			if ( null === $current || ! $current->is_active() ) {
				return new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, 'webhook_craft_credential_unavailable' );
			}
		}

		return null;
	}

	/**
	 * The request to send: stored headers, then the content type, the plugin's IDs, the
	 * idempotency key and the authentication header.
	 *
	 * @param DeliveryRecord        $delivery   Delivery.
	 * @param StoredRequest         $stored     Its request.
	 * @param CredentialRecord|null $credential Its credential.
	 * @throws \RuntimeException When an added header repeats another one, or the secret
	 *                           cannot be read.
	 */
	private function outbound( DeliveryRecord $delivery, StoredRequest $stored, ?CredentialRecord $credential ): OutboundRequest {
		$headers = $stored->headers;
		if ( null !== $stored->content_type ) {
			$headers[] = array( 'Content-Type', $stored->content_type );
		}

		$headers[] = array( HeaderPolicy::DELIVERY_ID_HEADER, $delivery->uuid );
		$headers[] = array( HeaderPolicy::EVENT_ID_HEADER, $delivery->event_uuid );
		if ( null !== $stored->idempotency_header ) {
			$headers[] = array( $stored->idempotency_header, $delivery->idempotency_key );
		}

		if ( null !== $credential ) {
			$headers[] = AuthenticationHeader::for( $credential, $this->credentials->secret( $credential ) );
		}

		// The stored headers passed the header policy; the headers added here must not repeat
		// one of them, nor each other (an API-key header named like a stored header).
		$names = array_map( static fn ( array $header ): string => strtolower( $header[0] ), $headers );
		if ( count( $names ) !== count( array_unique( $names ) ) ) {
			throw new \RuntimeException( 'webhook_craft_header_duplicate' );
		}

		return new OutboundRequest( $stored->method, $stored->url, $headers, $stored->body, $stored->timeout_seconds );
	}

	/**
	 * Writes the attempt's outcome and schedules a retry. A lost lease means another outcome
	 * was already recorded, and is noted in health.
	 *
	 * @param Claim          $claim   The claim.
	 * @param AttemptOutcome $outcome Outcome.
	 * @throws Throwable When the write fails.
	 */
	private function finish( Claim $claim, AttemptOutcome $outcome ): void {
		if ( ! $this->queue->finish( $claim, $outcome ) ) {
			$this->health->record( 'webhook_craft_lease_lost' );

			return;
		}

		if ( DeliveryRecord::RETRY_WAIT === $outcome->status && null !== $outcome->next_attempt_at ) {
			$due = strtotime( $outcome->next_attempt_at . ' UTC' );
			if ( false === $due || ! $this->scheduler->schedule_delivery( $claim->delivery_id, $due ) ) {
				// The due time is stored, so the watchdog schedules it later.
				$this->health->record( 'webhook_craft_schedule_failed' );
			}
		}
	}

	/**
	 * Whether the delivery's flow may still send it: not deleted, and enabled unless the
	 * delivery is a test send (D37).
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @throws Throwable When the read fails.
	 */
	private function flow_enabled( DeliveryRecord $delivery ): bool {
		$flow = $this->flows->find( $delivery->flow_id );

		return null !== $flow && ( $flow->enabled || $delivery->is_test ) && null === $flow->deleted_at;
	}

	/**
	 * A stable code for an error: its message when that is a `webhook_craft_*` code.
	 *
	 * @param Throwable $error Error.
	 */
	private static function code( Throwable $error ): string {
		$message = $error->getMessage();

		return 1 === preg_match( '/^webhook_craft_[a-z0-9]+(?:_[a-z0-9]+)*\z/', $message ) ? $message : 'webhook_craft_send_preparation_failed';
	}
}
