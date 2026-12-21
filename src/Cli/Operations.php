<?php
/**
 * Operations behind the WP-CLI commands.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Cli;

use Closure;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Application\Execution\SendGateInterface;
use WPVibes\WebhookCraft\Application\Execution\Watchdog;
use WPVibes\WebhookCraft\Application\Maintenance\RetentionJob;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRetention;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;
use WPVibes\WebhookCraft\Rest\HealthController;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * What `wp webhook-craft` does (ARCHITECTURE.md §15; D69), without WP-CLI itself, so it can
 * be tested. Each operation uses the same services and checks as the admin:
 *
 * - `health`: the facts of `GET /health`: codes, counts and times, never a URL, payload,
 *   secret or personal data;
 * - `reconcile`: one watchdog pass with a chosen batch size. It schedules due deliveries
 *   only while the send gate is open, as the watchdog does every five minutes, and returns
 *   the codes of the steps that failed, which the command reports as a failure;
 * - `prune`: one retention pass, or with `dry_run` the counts it would act on, changing
 *   nothing;
 * - `pause` and `resume`: the global pause, through the same checks as the settings screen.
 *   Resuming needs an explicit confirmation, acknowledges a resume hold, and needs a choice
 *   for waiting deliveries when there are any.
 *
 * Nothing here sends a request. The results hold no URL: the site's recorded and current
 * addresses are reduced to whether they match.
 */
final class Operations {

	public const MAX_LIMIT = 500;

	/**
	 * Constructor.
	 *
	 * @param Closure                 $services  Builds the services, or null while the schema is not current.
	 * @param \wpdb                   $wpdb      Database.
	 * @param ClockInterface          $clock     Clock.
	 * @param SchedulerInterface|null $scheduler Scheduler; Action Scheduler when omitted.
	 * @param SendGateInterface|null  $gate      Send gate; the site's when omitted.
	 * @phpstan-param Closure(): ?RestServices $services
	 */
	public function __construct(
		private readonly Closure $services,
		private readonly \wpdb $wpdb,
		private readonly ClockInterface $clock,
		private readonly ?SchedulerInterface $scheduler = null,
		private readonly ?SendGateInterface $gate = null
	) {
	}

	/**
	 * The health facts.
	 *
	 * @return array<string, mixed>
	 */
	public function health(): array {
		return ( new HealthController( ( $this->services )(), $this->clock, $this->wpdb ) )->report();
	}

	/**
	 * One watchdog pass over at most `$limit` rows per step.
	 *
	 * @param int $limit Rows per step, 1–500.
	 * @return array{expired: int, scheduled: int, errors: list<string>, send_gate: string|null}
	 * @throws PersistenceException When the limit is out of range, the schema is not current or no scheduler is available.
	 */
	public function reconcile( int $limit ): array {
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			throw new PersistenceException( 'webhook_craft_limit_invalid' );
		}
		$this->services();
		if ( null === $this->scheduler && ! function_exists( 'as_schedule_single_action' ) ) {
			throw new PersistenceException( 'webhook_craft_scheduler_unavailable' );
		}

		$site = SiteSendGate::from_wordpress();
		$gate = $this->gate ?? $site;

		return ( new Watchdog( new DeliveryQueue( $this->wpdb, $this->clock ), $this->scheduler ?? new ActionSchedulerQueue(), new DispatchHealth(), $gate, $limit ) )->run()
			+ array( 'send_gate' => $gate->allows() ? null : $site->reason() );
	}

	/**
	 * One retention pass, or what it would act on.
	 *
	 * @param bool $dry_run Count only; change nothing.
	 * @return array<string, int>
	 * @throws PersistenceException When the schema is not current or a query fails.
	 */
	public function prune( bool $dry_run ): array {
		$this->services();
		$retention = new DeliveryRetention( $this->wpdb, $this->clock );
		if ( $dry_run ) {
			return $retention->preview( DataSettings::retention_days() ) + array( 'days' => DataSettings::retention_days() );
		}

		return ( new RetentionJob( $retention, $this->clock ) )->run() + array( 'days' => DataSettings::retention_days() );
	}

	/**
	 * Pauses all sending.
	 *
	 * @return array<string, mixed>
	 * @throws PersistenceException When the schema is not current or the setting is not saved.
	 */
	public function pause(): array {
		$services = $this->services();
		$services->control->apply( true, false, false, null );

		return self::state( $services->control->state( true ) );
	}

	/**
	 * Resumes sending: lifts the pause and acknowledges a resume hold.
	 *
	 * @param bool        $confirm Explicit confirmation.
	 * @param string|null $waiting `send` or `cancel` for the deliveries waiting meanwhile.
	 * @param bool        $origin  Record the site's current address as its own.
	 * @return array<string, mixed>
	 * @throws PersistenceException When unconfirmed, when a choice is missing, or when it is not saved.
	 */
	public function resume( bool $confirm, ?string $waiting, bool $origin ): array {
		if ( ! $confirm ) {
			throw new PersistenceException( 'webhook_craft_confirmation_required' );
		}
		$services = $this->services();
		$services->control->apply( false, true, $origin, $waiting );

		return self::state( $services->control->state( true ) );
	}

	/**
	 * The services, on a current schema only.
	 *
	 * @throws PersistenceException When the schema is not current.
	 */
	private function services(): RestServices {
		$services = ( $this->services )();
		if ( null === $services ) {
			throw new PersistenceException( 'webhook_craft_schema_not_current' );
		}

		return $services;
	}

	/**
	 * The send state without the site's addresses.
	 *
	 * @param array<string, mixed> $state From SendControl::state().
	 * @return array<string, mixed>
	 */
	private static function state( array $state ): array {
		$origin = $state['origin'] ?? null;

		return array(
			'paused'          => $state['paused'] ?? null,
			'resume_required' => $state['resume_required'] ?? null,
			'origin_matches'  => is_array( $origin ) ? ( $origin['matches'] ?? null ) : null,
			'send_gate'       => $state['send_gate'] ?? null,
			'waiting'         => $state['waiting'] ?? null,
		);
	}
}
