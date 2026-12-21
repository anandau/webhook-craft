<?php
/**
 * Test sends.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use Closure;
use DateTimeZone;
use InvalidArgumentException;
use WPVibes\WebhookCraft\Application\Privacy\SubjectResolverInterface;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventFilterInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanException;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanner;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * Queues a test send of a flow (ARCHITECTURE.md §13; D37; ADR-0021).
 *
 * - It uses the flow's published revision, enabled or not, never the draft.
 * - The sample is synthetic unless the caller chose a record it may read.
 * - The request is compiled, planned and frozen exactly as for a live event, and queued as an
 *   `is_test` delivery with one attempt. The worker sends it like any delivery, held by the
 *   same send gate; nothing is sent here.
 * - A flow that cannot produce a request for the sample is refused with a stable code and a
 *   pointer, and nothing is written.
 * - A test of a real record records that record's data subject, so erasure finds it as it
 *   finds live deliveries (D68); if that cannot be read, the test is refused (D74). A
 *   synthetic sample has none.
 */
final class TestDelivery {

	/**
	 * Constructor.
	 *
	 * @param Closure                       $catalog_for Catalog for a sample: `fn (SampleReference): EngineCatalog`.
	 * @param array                         $triggers    Triggers by ID.
	 * @param FlowRepository                $flows       Flows.
	 * @param CredentialRepository          $credentials Credentials.
	 * @param DeliveryRepository            $deliveries  Outbox.
	 * @param ClockInterface                $clock       Clock.
	 * @param string                        $locale      Site locale.
	 * @param DateTimeZone                  $timezone    Site time zone.
	 * @param SchedulerInterface|null       $scheduler   Schedules the attempt; null while the site may
	 *                                                   not send, when the watchdog schedules it later.
	 * @param SubjectResolverInterface|null $subjects    Finds a real record's data subject.
	 * @phpstan-param Closure(SampleReference): EngineCatalog $catalog_for
	 * @phpstan-param array<string, TriggerInterface> $triggers
	 */
	public function __construct(
		private readonly Closure $catalog_for,
		private readonly array $triggers,
		private readonly FlowRepository $flows,
		private readonly CredentialRepository $credentials,
		private readonly DeliveryRepository $deliveries,
		private readonly ClockInterface $clock,
		private readonly string $locale,
		private readonly DateTimeZone $timezone,
		private readonly ?SchedulerInterface $scheduler,
		private readonly ?SubjectResolverInterface $subjects = null
	) {
	}

	/**
	 * Queues a test send.
	 *
	 * @param FlowRecord      $flow   Flow, not deleted.
	 * @param SampleReference $sample Sample.
	 * @throws PreparationException When no request can be prepared for the sample.
	 * @throws PersistenceException When the flow is not published, or a query fails.
	 */
	public function queue( FlowRecord $flow, SampleReference $sample ): DeliveryRecord {
		if ( null === $flow->active_revision_id ) {
			throw new PersistenceException( 'webhook_craft_flow_not_published' );
		}

		$revision   = $this->flows->active_revision( $flow );
		$definition = StrictJsonDecoder::for_configuration()->decode( $this->flows->definition( $revision ) );
		$trigger    = $this->triggers[ $revision->trigger_id ] ?? null;
		if ( null === $trigger ) {
			throw new PreparationException( 'webhook_craft_trigger_unavailable', '/trigger/id' );
		}

		try {
			$event = $trigger->sample( $sample );
		} catch ( InvalidArgumentException ) {
			throw new PersistenceException( 'webhook_craft_sample_unavailable' );
		}

		if ( $trigger instanceof EventFilterInterface && ! $trigger->accepts( $event, $definition->object_get( 'trigger' )->object_get( 'options' ) ) ) {
			throw new PreparationException( 'webhook_craft_sample_excluded_by_trigger_options', '/trigger/options' );
		}

		// A real record's data subject, so erasure finds the test send (D68). If it cannot be
		// read, the test is refused before anything personal is prepared or kept (D74).
		$subject = null;
		$record  = $event->entities[0] ?? null;
		if ( null !== $record && ! $sample->is_synthetic() && null !== $this->subjects ) {
			try {
				$subject = $this->subjects->subject( $record );
			} catch ( \Throwable ) {
				throw new PreparationException( 'webhook_craft_subject_unresolved', '/sample' );
			}
		}

		try {
			$context  = EvaluationContext::create( $this->clock, $this->locale, $this->timezone );
			$compiled = ( new FlowCompiler( ( $this->catalog_for )( $sample ) ) )->compile( $definition, new ResolutionContext( $event ), $context );
			if ( ! $compiled->matched ) {
				throw new PreparationException( 'webhook_craft_conditions_not_matched', '/conditions' );
			}

			list( $credential_id, $reserved ) = FlowCredential::resolve( $this->credentials, $definition );

			$plan = RequestPlanner::plan( $definition, $compiled, $reserved );
		} catch ( EvaluationException | RequestPlanException $e ) {
			PreparationException::raise( $e->getMessage(), $e->pointer );
		}

		$delivery    = $definition->object_get( 'delivery' );
		$retry       = $delivery->object_get( 'retry_mode' )->raw();
		$idempotency = $delivery->object_get( 'receiver_idempotency' );
		$header      = $idempotency->is_missing() ? null : $idempotency->object_get( 'header' )->raw();
		$entity      = $event->entities[0] ?? null;

		$queued = $this->deliveries->enqueue_test(
			new DeliverySource(
				$revision,
				$event->event_id,
				$revision->trigger_id,
				null === $entity ? null : $entity->type,
				null === $entity ? null : $entity->id,
				// A hash of its own, so a test never satisfies live deduplication.
				hash( 'sha256', "webhook-craft-test-v1\n" . wp_generate_uuid4() ),
				$subject
			),
			FrozenRequest::encode( $plan, $credential_id, is_string( $header ) ? $header : null ),
			$credential_id,
			is_string( $retry ) ? $retry : 'safe_only'
		);

		// The row is durable; a job that fails to schedule is repaired by the watchdog.
		$this->scheduler?->schedule_delivery( $queued->id, $this->clock->now()->getTimestamp() );

		return $queued;
	}
}
