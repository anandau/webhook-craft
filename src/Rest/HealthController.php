<?php
/**
 * Health route.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Throwable;
use WP_REST_Response;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Application\Execution\Watchdog;
use WPVibes\WebhookCraft\Application\Maintenance\RetentionJob;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\PhoneNormalize;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AgentRecords;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRetention;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyReadiness;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;

/**
 * `GET /health` (ARCHITECTURE.md §13, §14.4; ADR-0020). Answers even while the schema is not
 * current, with what can be known then. It holds stable codes, counts and times only: no
 * URL, payload, secret or personal data. A part that cannot be read is null.
 */
final class HealthController {

	/**
	 * Seconds a due delivery may wait before health calls it overdue. The watchdog runs every
	 * five minutes, so fifteen minutes means it has missed several runs.
	 */
	public const OVERDUE_GRACE = 900;

	/**
	 * Constructor.
	 *
	 * @param RestServices|null   $services Services; null while the schema is not current.
	 * @param ClockInterface|null $clock    Clock for time windows; the system clock by default.
	 * @param \wpdb|null          $database Connection for the reads made here; the site's by
	 *                                      default. Give the services' own, so every read is on one.
	 */
	public function __construct(
		private readonly ?RestServices $services,
		private readonly ?ClockInterface $clock = null,
		private readonly ?\wpdb $database = null
	) {
	}

	/**
	 * `GET /health`.
	 */
	public function get(): WP_REST_Response {
		return new WP_REST_Response( $this->report() );
	}

	/**
	 * `GET /diagnostics` (§14.4): the health facts with the software versions, as a file an
	 * administrator can save and share. Like health, it holds no URL, payload, secret or
	 * personal data; the site's own address is left out too.
	 *
	 * @param string $version Plugin version.
	 */
	public function diagnostics( string $version ): WP_REST_Response {
		global $wpdb;

		$db = $this->database ?? $wpdb;

		$clock    = $this->clock ?? new SystemClock();
		$response = new WP_REST_Response(
			array(
				'format'       => 'webhook-craft-diagnostics-v1',
				'generated_at' => $clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				'versions'     => array(
					'plugin'      => $version,
					'wordpress'   => (string) get_bloginfo( 'version' ),
					'php'         => PHP_VERSION,
					'database'    => self::attempt( static fn (): string => (string) $db->db_server_info() ),
					'multisite'   => is_multisite(),
					'locale'      => get_locale(),
					'environment' => wp_get_environment_type(),
				),
				'health'       => $this->report(),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * The health facts.
	 *
	 * @return array<string, mixed>
	 */
	public function report(): array {
		global $wpdb;

		$db = $this->database ?? $wpdb;

		$services = $this->services;
		$schema   = self::attempt( static fn (): string => ( new Migrator( $db ) )->status() );
		$clock    = $this->clock ?? new SystemClock();
		$expired  = null === $services ? null : self::attempt( static fn (): array => ( new DeliveryRetention( $db, $clock ) )->expired( DataSettings::retention_days() ) );

		return array(
			'schema'       => $schema,
			'master_key'   => array(
				'current'  => MasterKeyReadiness::evaluate( MasterKeyReadiness::configured_value() ),
				'previous' => MasterKeyring::from_environment()->previous_status(),
			),
			'reencryption' => null === $services ? null : self::attempt( static fn (): ?int => self::pending( $services->rotation->pending() ) ),
			'send_gate'    => null === $services ? 'webhook_craft_schema_not_current' : SiteSendGate::from_wordpress()->reason(),
			'queue'        => array(
				'waiting'           => null === $services ? null : self::attempt( static fn (): int => $services->queue->waiting() ),
				'oldest_waiting_at' => null === $services ? null : self::attempt( static fn (): ?string => RestResponse::time( $services->queue->oldest_waiting() ) ),
				// Due for longer than the grace: the background jobs are probably not running.
				'overdue'           => null === $services ? null : self::attempt( static fn (): int => $services->queue->overdue( self::OVERDUE_GRACE ) ),
				// Live deliveries that failed or ended unknown in the last day.
				'problems_last_day' => null === $services ? null : self::attempt( static fn (): int => $services->queue->problems_since( DAY_IN_SECONDS ) ),
			),
			'scheduler'    => array(
				'available'          => function_exists( 'as_next_scheduled_action' ),
				'watchdog_scheduled' => function_exists( 'as_next_scheduled_action' ) ? self::attempt( static fn (): bool => false !== as_next_scheduled_action( Watchdog::HOOK, array(), SchedulerInterface::GROUP ) ) : null,
				'wp_cron_disabled'   => defined( 'DISABLE_WP_CRON' ) && true === constant( 'DISABLE_WP_CRON' ),
			),
			'dispatch'     => DispatchHealth::read(),
			'retention'    => RetentionJob::health() + array(
				'days'            => DataSettings::retention_days(),
				// Counted from the outbox, whichever step cancelled them; null when unreadable.
				'waiting_expired' => null === $expired ? null : $expired['count'],
				'last_expired_at' => null === $expired ? null : RestResponse::time( $expired['last_at'] ),
			),
			'converters'   => array(
				'phone' => PhoneNormalize::host_supports(),
			),
			// Agent tools (ADR-0029): whether WordPress offers them, and calls in the last day.
			'agents'       => array(
				'available' => AgentSettings::api_available(),
				'last_day'  => null === $services ? null : self::attempt( static fn (): array => ( new AgentRecords( $db, $clock ) )->last_day() ),
			),
			'integrations' => array(
				'woocommerce' => array(
					'version'     => WooCommerceSupport::version(),
					'unavailable' => WooCommerceSupport::unavailable_reason(),
				),
			),
			'environment'  => wp_get_environment_type(),
		);
	}

	/**
	 * Records awaiting re-encryption in total, or null when no current key is ready.
	 *
	 * @param array<string, int>|null $pending Per column.
	 */
	private static function pending( ?array $pending ): ?int {
		return null === $pending ? null : array_sum( $pending );
	}

	/**
	 * A part's value, or null when it cannot be read.
	 *
	 * @template T
	 * @param callable(): T $read Reads the part.
	 * @return T|null
	 */
	private static function attempt( callable $read ): mixed {
		try {
			return $read();
		} catch ( Throwable ) {
			return null;
		}
	}
}
