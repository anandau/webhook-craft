<?php
/**
 * Agent record cleanup.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Maintenance;

use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AgentRecords;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AiRequests;

/**
 * Deletes agent audit rows past the retention period and quota rows of past minutes
 * (ADR-0029). The watchdog runs it every five minutes; the agent tools may add audit rows
 * faster than one batch in that time, so a pass that still finds full batches asks for an
 * immediate continuation (`HOOK`), until the expired rows are gone.
 *
 * - Each pass deletes at most `BATCHES` batches of `RetentionJob::BATCH` rows per table.
 * - Rows inside the retention period are never deleted.
 * - A continuation that cannot be scheduled is recorded for health; the next watchdog pass
 *   continues anyway.
 */
final class AgentPurgeJob {

	/**
	 * The continuation's hook.
	 */
	public const HOOK = 'webhook_craft_agent_purge';

	/**
	 * Batches per pass.
	 */
	public const BATCHES = 5;

	/**
	 * Constructor.
	 *
	 * @param AgentRecords       $records   Audit and quota records.
	 * @param AiRequests         $ai        AI request log.
	 * @param SchedulerInterface $scheduler Scheduler, for the continuation.
	 * @param DispatchHealth     $health    Failure record.
	 */
	public function __construct(
		private readonly AgentRecords $records,
		private readonly AiRequests $ai,
		private readonly SchedulerInterface $scheduler,
		private readonly DispatchHealth $health
	) {
	}

	/**
	 * Runs one pass.
	 *
	 * @return array{deleted: int, continued: bool} Rows deleted, and whether a continuation was asked for.
	 * @throws \WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException When a delete fails.
	 */
	public function run(): array {
		$deleted = 0;
		for ( $batch = 0; $batch < self::BATCHES; $batch++ ) {
			$pass     = $this->records->purge( DataSettings::retention_days(), RetentionJob::BATCH );
			$ai       = $this->ai->purge( DataSettings::retention_days(), RetentionJob::BATCH );
			$deleted += $pass['audit'] + $pass['quota'] + $ai;
			if ( $pass['audit'] < RetentionJob::BATCH && $pass['quota'] < RetentionJob::BATCH && $ai < RetentionJob::BATCH ) {
				return array(
					'deleted'   => $deleted,
					'continued' => false,
				);
			}
		}

		if ( ! $this->scheduler->ensure_soon( self::HOOK ) ) {
			$this->health->record( 'webhook_craft_schedule_failed' );
		}

		return array(
			'deleted'   => $deleted,
			'continued' => true,
		);
	}
}
