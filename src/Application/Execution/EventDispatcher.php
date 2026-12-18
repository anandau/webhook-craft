<?php
/**
 * Event dispatcher.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use InvalidArgumentException;
use Throwable;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventFilterInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanException;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanner;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;

/**
 * Receives trigger events and writes the outbox (ARCHITECTURE.md §11.2 steps 1–2; ADR-0016).
 *
 * For each enabled, published flow on the event's trigger, in flow order:
 * 1. The trigger's options filter the event (e.g. post types).
 * 2. The revision's definition is decrypted and checksum-verified, then compiled against the
 *    event: conditions first, then payload and query. Root fields are resolved once per event
 *    and shared by every flow.
 * 3. Unmatched conditions write nothing (skips are not recorded by default).
 * 4. The request is planned and frozen, and a queued delivery is written with it. The
 *    deduplication hash is unique per site, flow, trigger and event identity, so the same
 *    event never queues a flow twice.
 * 5. A typed preparation error is written as a terminal `preparation_failed` delivery with
 *    its stable code; no request is stored.
 *
 * Nothing is sent and nothing is scheduled here (checkpoint 2C). One flow's failure never
 * affects another, and no error reaches the WordPress action that fired the event: what
 * cannot be written at all is counted in DispatchHealth.
 */
final class EventDispatcher implements EventSinkInterface {

	/**
	 * Constructor.
	 *
	 * @param FlowRepository                      $flows       Flows.
	 * @param CredentialRepository                $credentials Credentials.
	 * @param DeliveryRepository                  $deliveries  Outbox.
	 * @param FlowCompiler                        $compiler    Compiler over the current catalog.
	 * @param array<string, EventFilterInterface> $filters   Option filters by trigger ID.
	 * @param ClockInterface                      $clock       Clock.
	 * @param DispatchHealth                      $health      Failure record.
	 * @param string                              $site        Stable site identity, part of the hash.
	 * @param string                              $locale      Locale for evaluation.
	 * @param \DateTimeZone                       $timezone    Timezone for evaluation.
	 * @param int                                 $page_size   Flows read per page; every page is read.
	 * @param SchedulerInterface|null             $scheduler   Schedules each new delivery's first
	 *                                                         attempt; none until the transport
	 *                                                         is wired (checkpoint 2D).
	 */
	public function __construct(
		private readonly FlowRepository $flows,
		private readonly CredentialRepository $credentials,
		private readonly DeliveryRepository $deliveries,
		private readonly FlowCompiler $compiler,
		private readonly array $filters,
		private readonly ClockInterface $clock,
		private readonly DispatchHealth $health,
		private readonly string $site,
		private readonly string $locale,
		private readonly \DateTimeZone $timezone,
		private readonly int $page_size = FlowRepository::FLOW_PAGE_SIZE,
		private readonly ?SchedulerInterface $scheduler = null
	) {
	}

	/**
	 * Handles one event.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function emit( EventEnvelope $event ): void {
		if ( $event->is_sample ) {
			return;
		}

		// Every enabled flow is read, a bounded page at a time, so none is ever left out. A
		// failed read stops the event and is recorded; the flows not yet reached get nothing.
		$resolution = new ResolutionContext( $event );
		$after      = 0;
		$size       = max( 1, $this->page_size );
		do {
			try {
				$revisions = $this->flows->active_for_trigger( $event->trigger_id, $after, $size );
			} catch ( Throwable $e ) {
				$this->health->record( self::code( $e ) );

				return;
			}

			foreach ( $revisions as $revision ) {
				$after = $revision->flow_id;
				try {
					$this->dispatch( $event, $resolution, $revision );
				} catch ( Throwable $e ) {
					$this->health->record( self::code( $e ) );
				}
			}

			$full = count( $revisions ) === $size;
		} while ( $full );
	}

	/**
	 * The deduplication hash of a flow and an event identity.
	 *
	 * @param string        $site      Site identity.
	 * @param string        $flow_uuid Flow UUID.
	 * @param EventEnvelope $event     Event.
	 */
	public static function dedupe_hash( string $site, string $flow_uuid, EventEnvelope $event ): string {
		return hash( 'sha256', implode( "\n", array( 'webhook-craft-dedupe-v1', $site, $flow_uuid, $event->trigger_id, $event->dedupe_key ?? 'event:' . $event->event_id ) ) );
	}

	/**
	 * Prepares and writes one flow's delivery.
	 *
	 * @param EventEnvelope     $event      Event.
	 * @param ResolutionContext $resolution Shared resolution context.
	 * @param RevisionRecord    $revision   The flow's active revision.
	 * @throws Throwable When the outbox cannot be written.
	 */
	private function dispatch( EventEnvelope $event, ResolutionContext $resolution, RevisionRecord $revision ): void {
		$entity = $event->entities[0] ?? null;
		$source = new DeliverySource(
			$revision,
			$event->event_id,
			$event->trigger_id,
			null === $entity ? null : $entity->type,
			null === $entity ? null : $entity->id,
			self::dedupe_hash( $this->site, $revision->flow_uuid, $event )
		);

		try {
			$definition = StrictJsonDecoder::for_configuration()->decode( $this->flows->definition( $revision ) );

			$filter = $this->filters[ $event->trigger_id ] ?? null;
			if ( null !== $filter && ! $filter->accepts( $event, $definition->object_get( 'trigger' )->object_get( 'options' ) ) ) {
				return;
			}

			$context = EvaluationContext::create( $this->clock, $this->locale, $this->timezone );
			$result  = $this->compiler->compile( $definition, $resolution, $context );
			if ( ! $result->matched ) {
				return;
			}

			list( $credential_id, $reserved ) = $this->credential( $definition );

			$plan     = RequestPlanner::plan( $definition, $result, $reserved );
			$delivery = $definition->object_get( 'delivery' );
			$retry    = $delivery->object_get( 'retry_mode' )->raw();
			$attempts = $delivery->object_get( 'max_attempts' )->raw();
		} catch ( EvaluationException | RequestPlanException | JsonDecodeException | PersistenceException | VaultException | InvalidArgumentException $e ) {
			$this->deliveries->record_preparation_failure( $source, self::code( $e ), 'safe_only', 0 );

			return;
		}

		$idempotency = $delivery->object_get( 'receiver_idempotency' );
		$header      = $idempotency->is_missing() ? null : $idempotency->object_get( 'header' )->raw();

		list( $queued, $created ) = $this->deliveries->enqueue( $source, FrozenRequest::encode( $plan, $credential_id, is_string( $header ) ? $header : null ), $credential_id, is_string( $retry ) ? $retry : 'safe_only', is_int( $attempts ) ? $attempts : 1 );

		// The row is durable now; a job that fails to schedule is repaired by the watchdog.
		if ( $created && null !== $this->scheduler && ! $this->scheduler->schedule_delivery( $queued->id, $this->clock->now()->getTimestamp() ) ) {
			$this->health->record( 'webhook_craft_schedule_failed' );
		}
	}

	/**
	 * The active credential the flow authenticates with, and the header names it reserves.
	 *
	 * @param DataValue $definition Definition.
	 * @return array{int|null, list<string>}
	 * @throws RequestPlanException When it is missing, revoked or of another type.
	 * @throws PersistenceException When the read fails.
	 */
	private function credential( DataValue $definition ): array {
		$authentication = $definition->object_get( 'destination' )->object_get( 'authentication' );
		$type           = $authentication->object_get( 'type' )->raw();
		if ( 'none' === $type ) {
			return array( null, array() );
		}

		$alias      = $authentication->object_get( 'credential' )->raw();
		$credential = is_string( $alias ) ? $this->credentials->find_by_uuid( $alias ) : null;
		if ( null === $credential || ! $credential->is_active() || $credential->type->value !== $type ) {
			RequestPlanException::raise( 'webhook_craft_credential_unavailable', '/destination/authentication/credential' );
		}

		return array( $credential->id, isset( $credential->public_config['header'] ) ? array( $credential->public_config['header'] ) : array() );
	}

	/**
	 * A stable code for an error: its message when that is a `webhook_craft_*` code.
	 *
	 * @param Throwable $error Error.
	 */
	private static function code( Throwable $error ): string {
		$message = $error->getMessage();

		return 1 === preg_match( '/^webhook_craft_[a-z0-9]+(?:_[a-z0-9]+)*\z/', $message ) ? $message : 'webhook_craft_preparation_failed';
	}
}
