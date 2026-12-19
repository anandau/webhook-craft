<?php
/**
 * Cancel and replay.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use RuntimeException;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Engine\Request\UrlPolicy;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * An administrator's actions on one delivery (ARCHITECTURE.md §11.1, §11.3; ADR-0021).
 *
 * - **Cancel** closes a queued or retrying delivery. A delivery being sent cannot be cancelled:
 *   its request may already have left.
 * - **Replay** queues a new delivery linked to a finished one, with the same frozen method,
 *   URL, headers and body. The credential's current secret is used. The idempotency key is
 *   kept (`preserve`, the default when the receiver supports one) or replaced (`new`). A test
 *   send, a delivery still in progress, one without a stored request, one whose flow is
 *   disabled or deleted, whose credential is revoked or whose destination fails the endpoint
 *   policy is never replayed. Nothing is sent here.
 * - A replay names how many replays of the delivery the administrator saw. Only the next one
 *   is written: a second click, or two administrators confirming the same view, write one
 *   replay and the other is a conflict (D41).
 */
final class DeliveryActions {

	/**
	 * States a replay may start from.
	 */
	private const REPLAYABLE = array( DeliveryRecord::DELIVERED, DeliveryRecord::FAILED, DeliveryRecord::UNKNOWN, DeliveryRecord::BLOCKED, DeliveryRecord::CANCELLED );

	/**
	 * Constructor.
	 *
	 * @param DeliveryRepository      $deliveries  Outbox.
	 * @param DeliveryQueue           $queue       State changes.
	 * @param FlowRepository          $flows       Flows.
	 * @param CredentialRepository    $credentials Credentials.
	 * @param ClockInterface          $clock       Clock.
	 * @param SchedulerInterface|null $scheduler   Schedules a replay; null while the site may
	 *                                             not send, when the watchdog schedules it later.
	 */
	public function __construct(
		private readonly DeliveryRepository $deliveries,
		private readonly DeliveryQueue $queue,
		private readonly FlowRepository $flows,
		private readonly CredentialRepository $credentials,
		private readonly ClockInterface $clock,
		private readonly ?SchedulerInterface $scheduler
	) {
	}

	/**
	 * Cancels a waiting delivery.
	 *
	 * @param int $id Delivery ID.
	 * @throws PersistenceException When it does not exist, is being sent or has finished, or a
	 *                              query fails.
	 */
	public function cancel( int $id ): void {
		$delivery = $this->find( $id );
		if ( ! $this->queue->close_waiting( $delivery->id, DeliveryRecord::CANCELLED, 'webhook_craft_cancelled_by_admin' ) ) {
			// Not waiting when the update ran: say why from its state now.
			$now = $this->deliveries->find( $id );
			throw new PersistenceException( null !== $now && DeliveryRecord::SENDING === $now->status ? 'webhook_craft_delivery_in_flight' : 'webhook_craft_delivery_not_waiting' );
		}
	}

	/**
	 * Why a delivery cannot be replayed, or null. Reads the flow and the credential.
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @throws PersistenceException When a read fails.
	 */
	public function blocker( DeliveryRecord $delivery ): ?string {
		if ( $delivery->is_test || ! in_array( $delivery->status, self::REPLAYABLE, true ) ) {
			return 'webhook_craft_delivery_not_replayable';
		}

		if ( ! $delivery->has_request ) {
			return 'webhook_craft_delivery_request_erased';
		}

		$flow = $this->flows->find( $delivery->flow_id );
		if ( null === $flow || ! $flow->enabled || null !== $flow->deleted_at ) {
			return 'webhook_craft_flow_disabled';
		}

		if ( null !== $delivery->credential_id ) {
			$credential = $this->credentials->find( $delivery->credential_id );
			if ( null === $credential || ! $credential->is_active() ) {
				return 'webhook_craft_credential_unavailable';
			}
		}

		return null;
	}

	/**
	 * Queues a replay.
	 *
	 * @param int         $id       Delivery ID.
	 * @param string|null $mode     `preserve` or `new`; null chooses `preserve` when the
	 *                              receiver supports an idempotency key, else `new`.
	 * @param int         $expected How many replays of it the administrator saw.
	 * @throws PersistenceException When it cannot be replayed, another replay was written since
	 *                              the administrator looked, or a query fails.
	 */
	public function replay( int $id, ?string $mode, int $expected ): DeliveryRecord {
		$delivery = $this->find( $id );
		$blocker  = $this->blocker( $delivery );
		if ( null !== $blocker ) {
			PersistenceException::raise( $blocker );
		}

		$json = $this->deliveries->request( $delivery );
		try {
			$stored = FrozenRequest::decode( $json );
		} catch ( RuntimeException ) {
			throw new PersistenceException( 'webhook_craft_delivery_not_replayable' );
		}

		if ( null !== UrlPolicy::violation( $stored->url ) ) {
			throw new PersistenceException( 'webhook_craft_destination_not_allowed' );
		}

		$supported = null !== $stored->idempotency_header;
		$mode    ??= $supported ? DeliveryRepository::REPLAY_PRESERVE : DeliveryRepository::REPLAY_NEW;
		if ( DeliveryRepository::REPLAY_PRESERVE === $mode && ! $supported ) {
			throw new PersistenceException( 'webhook_craft_idempotency_unsupported' );
		}

		$count = $this->deliveries->replays( $delivery );
		if ( $count >= DeliveryRepository::MAX_REPLAYS ) {
			throw new PersistenceException( 'webhook_craft_replay_limit' );
		}

		if ( $expected !== $count ) {
			// Replayed since the administrator looked.
			throw new PersistenceException( 'webhook_craft_replay_conflict' );
		}

		// The sequence number's hash is unique: of two requests that saw the same count, one
		// writes the replay and the other finds it written.
		list( $replay, $created ) = $this->deliveries->replay( $delivery, $json, $mode, $count + 1 );
		if ( ! $created ) {
			throw new PersistenceException( 'webhook_craft_replay_conflict' );
		}

		// The row is durable; a job that fails to schedule is repaired by the watchdog.
		$this->scheduler?->schedule_delivery( $replay->id, $this->clock->now()->getTimestamp() );

		return $replay;
	}

	/**
	 * A delivery, or not found.
	 *
	 * @param int $id Delivery ID.
	 * @throws PersistenceException When it does not exist or the read fails.
	 */
	private function find( int $id ): DeliveryRecord {
		$delivery = $this->deliveries->find( $id );
		if ( null === $delivery ) {
			throw new PersistenceException( 'webhook_craft_delivery_not_found' );
		}

		return $delivery;
	}
}
