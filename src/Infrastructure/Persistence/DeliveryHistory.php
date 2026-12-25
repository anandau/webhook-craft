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
	 * Days of live deliveries a flow's recent counts cover.
	 */
	public const RECENT_DAYS = 7;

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
					"SELECT id, uuid, flow_id, trigger_id, status, is_test, attempt_count, max_attempts, last_http_status, last_error_code, created_at, next_attempt_at, terminal_at, source_type, source_id, parent_delivery_id, replay_mode FROM %i WHERE (%d = 0 OR flow_id = %d) AND (%s = '' OR status = %s) AND (%d = 0 OR id < %d) ORDER BY id DESC LIMIT %d",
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

		return self::summaries( $rows );
	}

	/**
	 * A numbered page of deliveries, newest first, and how many match (ADR-0021).
	 *
	 * @param int|null    $flow_id  Only this flow's deliveries.
	 * @param string|null $status   Only deliveries in this state.
	 * @param bool|null   $test     Only test sends (true) or only live deliveries (false).
	 * @param int         $page     Page, from 1.
	 * @param int         $per_page Page size, 1–100.
	 * @return array{list<DeliverySummary>, int}
	 * @throws PersistenceException When the state or page is invalid, or a query fails.
	 */
	public function page( ?int $flow_id, ?string $status, ?bool $test, int $page, int $per_page ): array {
		if ( null !== $status && ! in_array( $status, self::STATES, true ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_delivery_state' );
		}

		if ( $page < 1 || $per_page < 1 || $per_page > self::MAX_PAGE ) {
			throw new PersistenceException( 'webhook_craft_invalid_page' );
		}

		$wpdb = $this->wpdb;
		// 0, '' and -1 mean "no filter"; IDs and states are never 0 or '', and is_test is 0 or 1.
		$kind  = null === $test ? -1 : (int) $test;
		$total = (int) Database::read(
			$wpdb,
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE (%d = 0 OR flow_id = %d) AND (%s = '' OR status = %s) AND (%d = -1 OR is_test = %d)",
					$wpdb->prefix . Schema::DELIVERIES,
					(int) $flow_id,
					(int) $flow_id,
					(string) $status,
					(string) $status,
					$kind,
					$kind
				)
			)
		);

		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, uuid, flow_id, trigger_id, status, is_test, attempt_count, max_attempts, last_http_status, last_error_code, created_at, next_attempt_at, terminal_at, source_type, source_id, parent_delivery_id, replay_mode FROM %i WHERE (%d = 0 OR flow_id = %d) AND (%s = '' OR status = %s) AND (%d = -1 OR is_test = %d) ORDER BY id DESC LIMIT %d OFFSET %d",
					$wpdb->prefix . Schema::DELIVERIES,
					(int) $flow_id,
					(int) $flow_id,
					(string) $status,
					(string) $status,
					$kind,
					$kind,
					$per_page,
					( $page - 1 ) * $per_page
				),
				ARRAY_A
			)
		);

		return array( self::summaries( $rows ), $total );
	}

	/**
	 * A delivery's summary.
	 *
	 * @param int $id Delivery ID.
	 * @throws PersistenceException When the read fails.
	 */
	public function summary( int $id ): ?DeliverySummary {
		$wpdb = $this->wpdb;
		$rows = Database::read( $wpdb, $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, flow_id, trigger_id, status, is_test, attempt_count, max_attempts, last_http_status, last_error_code, created_at, next_attempt_at, terminal_at, source_type, source_id, parent_delivery_id, replay_mode FROM %i WHERE id = %d', $wpdb->prefix . Schema::DELIVERIES, $id ), ARRAY_A ) );

		return self::summaries( $rows )[0] ?? null;
	}

	/**
	 * Recent live delivery counts of some flows, by state, and each flow's last live delivery
	 * (ARCHITECTURE.md §14.1). Counts cover the last RECENT_DAYS days; test sends are left out.
	 *
	 * @param int[]  $flow_ids Flow IDs.
	 * @param string $since    Start of the window (UTC DATETIME).
	 * @return array<int, array{counts: array<string, int>, last_at: string|null, last: array{status: string, http_status: int|null, at: string}|null}> By flow ID.
	 * @throws PersistenceException When a query fails.
	 * @phpstan-param list<int> $flow_ids
	 */
	public function activity( array $flow_ids, string $since ): array {
		$activity = array();
		foreach ( $flow_ids as $flow_id ) {
			$activity[ $flow_id ] = array(
				'counts'  => array(),
				'last_at' => null,
				'last'    => null,
			);
		}

		if ( array() === $activity ) {
			return $activity;
		}

		// Only the asked flows are read, on the (flow_id, created_at, id) index; there is one
		// placeholder per flow, and a page holds at most 100.
		$wpdb  = $this->wpdb;
		$ids   = array_keys( $activity );
		$table = $wpdb->prefix . Schema::DELIVERIES;

		$counts = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT flow_id, status, COUNT(*) AS n FROM %i WHERE flow_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND created_at >= %s AND is_test = 0 GROUP BY flow_id, status',
					array_merge( array( $table ), $ids, array( $since ) )
				),
				ARRAY_A
			)
		);
		foreach ( is_array( $counts ) ? $counts : array() as $row ) {
			if ( is_array( $row ) && isset( $activity[ (int) $row['flow_id'] ] ) ) {
				$activity[ (int) $row['flow_id'] ]['counts'][ (string) $row['status'] ] = (int) $row['n'];
			}
		}

		// Each flow's newest live delivery: one index lookup per flow, newest first.
		$last = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT d.flow_id, d.status, d.last_http_status, d.created_at FROM %i f JOIN %i d ON d.id = ( SELECT l.id FROM %i l WHERE l.flow_id = f.id AND l.is_test = 0 ORDER BY l.created_at DESC, l.id DESC LIMIT 1 ) WHERE f.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_merge( array( $wpdb->prefix . Schema::FLOWS, $table, $table ), $ids )
				),
				ARRAY_A
			)
		);
		foreach ( is_array( $last ) ? $last : array() as $row ) {
			if ( is_array( $row ) && isset( $activity[ (int) $row['flow_id'] ] ) && is_string( $row['created_at'] ) ) {
				$activity[ (int) $row['flow_id'] ]['last_at'] = $row['created_at'];
				$activity[ (int) $row['flow_id'] ]['last']    = array(
					'status'      => (string) $row['status'],
					'http_status' => null === $row['last_http_status'] ? null : (int) $row['last_http_status'],
					'at'          => $row['created_at'],
				);
			}
		}

		return $activity;
	}

	/**
	 * Summaries from rows.
	 *
	 * @param mixed $rows Rows.
	 * @return list<DeliverySummary>
	 */
	private static function summaries( mixed $rows ): array {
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
					null === $row['terminal_at'] ? null : (string) $row['terminal_at'],
					null === $row['source_type'] ? null : (string) $row['source_type'],
					null === $row['source_id'] ? null : (int) $row['source_id'],
					null === $row['parent_delivery_id'] ? null : (int) $row['parent_delivery_id'],
					null === $row['replay_mode'] ? null : (string) $row['replay_mode']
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
