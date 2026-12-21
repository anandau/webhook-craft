<?php
/**
 * A data subject's deliveries.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Finds and erases the deliveries of a data subject, by the keyed hashes of its identity
 * (decision D68, ADR-0028). Every delivery is found the same way, originals, replays and test
 * sends alike, since each carries its subject's hash.
 *
 * Erasing a delivery, in one statement on its row:
 * - a waiting send (queued or retrying) is cancelled with `webhook_craft_subject_erased`;
 *   one being sent cannot be stopped, and the worker blocks it if it is retried;
 * - the frozen request, the subject hash, the encrypted identity and the source type and ID
 *   are cleared, and the deduplication hash is replaced by a random value;
 * - flow, revision, trigger, status, times, attempt counts and HTTP codes are kept.
 *
 * A concurrent key rotation cannot restore anything: it rewrites a ciphertext only while it
 * is still the one it read. A replay waiting on the row's lock finds the request gone.
 */
final class SubjectDeliveries {

	public const ERASED = 'webhook_craft_subject_erased';

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb  Database.
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct( private readonly \wpdb $wpdb, private readonly ClockInterface $clock ) {
	}

	/**
	 * One page of the subject's deliveries, oldest first: what the exporter lists, no content.
	 *
	 * @param array $refs  The subject's keyed hashes.
	 * @param int   $page  Page, from 1.
	 * @param int   $limit Deliveries per page, 1–500.
	 * @phpstan-param list<string> $refs
	 * @return list<array{uuid: string, trigger_id: string, status: string, is_test: bool, is_replay: bool, created_at: string}>
	 * @throws PersistenceException When the read fails.
	 */
	public function page( array $refs, int $page, int $limit ): array {
		$refs = self::valid( $refs );
		if ( array() === $refs ) {
			return array();
		}

		$wpdb  = $this->wpdb;
		$limit = max( 1, min( 500, $limit ) );
		$rows  = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT uuid, trigger_id, status, is_test, parent_delivery_id, created_at FROM %i WHERE data_subject_ref IN (' . implode( ', ', array_fill( 0, count( $refs ), '%s' ) ) . ') ORDER BY id LIMIT %d OFFSET %d',
					array_merge( array( $wpdb->prefix . Schema::DELIVERIES ), $refs, array( $limit, ( max( 1, $page ) - 1 ) * $limit ) )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'uuid'       => (string) $row['uuid'],
				'trigger_id' => (string) $row['trigger_id'],
				'status'     => (string) $row['status'],
				'is_test'    => '1' === (string) $row['is_test'],
				'is_replay'  => null !== $row['parent_delivery_id'],
				'created_at' => (string) $row['created_at'],
			);
		}

		return $items;
	}

	/**
	 * Erases up to `$limit` of the subject's deliveries. Erased ones no longer match, so each
	 * call takes the next ones; it is done when none of the subject's deliveries is left.
	 *
	 * @param array $refs  The subject's keyed hashes.
	 * @param int   $limit Deliveries per call, 1–500.
	 * @phpstan-param list<string> $refs
	 * @return array{erased: int, done: bool}
	 * @throws PersistenceException When a query fails.
	 */
	public function erase( array $refs, int $limit ): array {
		$refs = self::valid( $refs );
		if ( array() === $refs ) {
			return array(
				'erased' => 0,
				'done'   => true,
			);
		}

		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . Schema::DELIVERIES;
		$limit = max( 1, min( 500, $limit ) );
		$ids   = Database::read(
			$wpdb,
			$wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE data_subject_ref IN (' . implode( ', ', array_fill( 0, count( $refs ), '%s' ) ) . ') ORDER BY id LIMIT %d', array_merge( array( $table ), $refs, array( $limit ) ) ) )
		);
		if ( ! is_array( $ids ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$now    = $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$erased = 0;
		foreach ( $ids as $id ) {
			// MySQL assigns left to right, so the waiting check reads the status before it is
			// changed: `status` is assigned last.
			$erased += Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'UPDATE %i SET next_attempt_at = IF(status IN (%s, %s), NULL, next_attempt_at), terminal_at = IF(status IN (%s, %s), %s, terminal_at), last_error_code = IF(status IN (%s, %s), %s, last_error_code), request_cipher = NULL, data_subject_ref = NULL, data_subject_cipher = NULL, source_type = NULL, source_id = NULL, dedupe_hash = %s, updated_at = %s, status = IF(status IN (%s, %s), %s, status) WHERE id = %d AND data_subject_ref IN (' . implode( ', ', array_fill( 0, count( $refs ), '%s' ) ) . ')',
						array_merge(
							array(
								$table,
								DeliveryRecord::QUEUED,
								DeliveryRecord::RETRY_WAIT,
								DeliveryRecord::QUEUED,
								DeliveryRecord::RETRY_WAIT,
								$now,
								DeliveryRecord::QUEUED,
								DeliveryRecord::RETRY_WAIT,
								self::ERASED,
								bin2hex( random_bytes( 32 ) ),
								$now,
								DeliveryRecord::QUEUED,
								DeliveryRecord::RETRY_WAIT,
								DeliveryRecord::CANCELLED,
								(int) $id,
							),
							$refs
						)
					)
				)
			);
		}

		// Done only when nothing of the subject is left: a replay written from a delivery
		// while this step ran (before that delivery was erased) is found by the next step
		// (D74, F1). Once its original is erased, no new replay can be made.
		$left = Database::read(
			$wpdb,
			$wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE data_subject_ref IN (' . implode( ', ', array_fill( 0, count( $refs ), '%s' ) ) . ') LIMIT 1', array_merge( array( $table ), $refs ) ) )
		);

		return array(
			'erased' => $erased,
			'done'   => null === $left,
		);
	}

	/**
	 * Only well-formed hashes, without duplicates.
	 *
	 * @param array $refs Hashes.
	 * @phpstan-param list<string> $refs
	 * @return list<string>
	 */
	private static function valid( array $refs ): array {
		return array_values( array_unique( array_filter( $refs, static fn ( string $ref ): bool => 1 === preg_match( '/^[0-9a-f]{64}\z/', $ref ) ) ) );
	}
}
