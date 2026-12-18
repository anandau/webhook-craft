<?php
/**
 * Delivery history.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * Read-only delivery history (ARCHITECTURE.md §11, §14.3; ADR-0017). Lists never read a
 * request body or URL: they select safe columns only. Pages run newest first by ID, with an
 * exclusive `before` cursor. Authorization is the caller's job (the REST layer, Phase 3).
 */
final class DeliveryHistory {

	public const MAX_PAGE = 100;

	/**
	 * Every delivery state.
	 */
	private const STATES = array( DeliveryRecord::QUEUED, DeliveryRecord::RETRY_WAIT, DeliveryRecord::SENDING, DeliveryRecord::DELIVERED, DeliveryRecord::FAILED, DeliveryRecord::UNKNOWN, DeliveryRecord::BLOCKED, DeliveryRecord::CANCELLED, DeliveryRecord::PREPARATION_FAILED );

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database.
	 */
	public function __construct( private readonly \wpdb $wpdb ) {
	}

	/**
	 * A page of deliveries, newest first.
	 *
	 * @param int|null    $flow_id Only this flow's deliveries.
	 * @param string|null $status  Only deliveries in this state.
	 * @param int|null    $before  Only deliveries with a lower ID.
	 * @param int         $limit   Page size, 1–100.
	 * @return list<DeliverySummary>
	 * @throws PersistenceException When the state is unknown or the query fails.
	 */
	public function deliveries( ?int $flow_id = null, ?string $status = null, ?int $before = null, int $limit = 50 ): array {
		if ( null !== $status && ! in_array( $status, self::STATES, true ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_delivery_state' );
		}

		$wpdb = $this->wpdb;
		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					// 0 and '' mean "no filter"; IDs and states are never 0 or ''.
					"SELECT id, uuid, flow_id, trigger_id, status, is_test, attempt_count, max_attempts, last_http_status, last_error_code, created_at, next_attempt_at, terminal_at FROM %i WHERE (%d = 0 OR flow_id = %d) AND (%s = '' OR status = %s) AND (%d = 0 OR id < %d) ORDER BY id DESC LIMIT %d",
					$wpdb->prefix . Schema::DELIVERIES,
					(int) $flow_id,
					(int) $flow_id,
					(string) $status,
					(string) $status,
					(int) $before,
					(int) $before,
					max( 1, min( self::MAX_PAGE, $limit ) )
				),
				ARRAY_A
			)
		);

		$page = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$page[] = new DeliverySummary(
					(int) $row['id'],
					(string) $row['uuid'],
					(int) $row['flow_id'],
					(string) $row['trigger_id'],
					(string) $row['status'],
					'1' === (string) $row['is_test'],
					(int) $row['attempt_count'],
					(int) $row['max_attempts'],
					null === $row['last_http_status'] ? null : (int) $row['last_http_status'],
					null === $row['last_error_code'] ? null : (string) $row['last_error_code'],
					(string) $row['created_at'],
					null === $row['next_attempt_at'] ? null : (string) $row['next_attempt_at'],
					null === $row['terminal_at'] ? null : (string) $row['terminal_at']
				);
			}
		}

		return $page;
	}

	/**
	 * A delivery's attempts, in order.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @return list<AttemptSummary>
	 * @throws PersistenceException When the query fails.
	 */
	public function attempts( int $delivery_id ): array {
		$wpdb = $this->wpdb;
		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT attempt_no, started_at, finished_at, outcome, http_status, duration_ms, error_code FROM %i WHERE delivery_id = %d ORDER BY attempt_no',
					$wpdb->prefix . Schema::ATTEMPTS,
					$delivery_id
				),
				ARRAY_A
			)
		);

		$attempts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$attempts[] = new AttemptSummary(
					(int) $row['attempt_no'],
					(string) $row['started_at'],
					null === $row['finished_at'] ? null : (string) $row['finished_at'],
					(string) $row['outcome'],
					null === $row['http_status'] ? null : (int) $row['http_status'],
					null === $row['duration_ms'] ? null : (int) $row['duration_ms'],
					null === $row['error_code'] ? null : (string) $row['error_code']
				);
			}
		}

		return $attempts;
	}
}
