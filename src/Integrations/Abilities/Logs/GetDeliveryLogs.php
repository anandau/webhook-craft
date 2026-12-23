<?php
/**
 * The get-delivery-logs tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Logs;

use Throwable;
use WP_Error;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/get-delivery-logs`: one page of deliveries, newest first, as safe summaries
 * (LogAbility; ADR-0030).
 */
final class GetDeliveryLogs extends LogAbility {

	/**
	 * Most deliveries per page.
	 */
	public const MAX_PER_PAGE = 50;

	/**
	 * Delivery states an agent can filter by.
	 */
	public const STATES = array( DeliveryRecord::QUEUED, DeliveryRecord::RETRY_WAIT, DeliveryRecord::SENDING, DeliveryRecord::DELIVERED, DeliveryRecord::FAILED, DeliveryRecord::UNKNOWN, DeliveryRecord::BLOCKED, DeliveryRecord::CANCELLED, DeliveryRecord::PREPARATION_FAILED );

	/**
	 * Name.
	 */
	public function name(): string {
		return 'get-delivery-logs';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'List webhook deliveries', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Lists Webhook Craft deliveries, newest first, with their state, attempt counts, last HTTP status, last error code and times. Never includes a request or response, address, header or customer data.', 'webhook-craft' );
	}

	/**
	 * A list names no single delivery.
	 *
	 * @param array<string, mixed>          $input  Input.
	 * @param array<string, mixed>|WP_Error $result Result.
	 */
	public function target( array $input, array|WP_Error|null $result = null ): ?int {
		return null;
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'flow_id'  => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Only this flow\'s deliveries.', 'webhook-craft' ),
				),
				'status'   => array(
					'type' => 'string',
					'enum' => self::STATES,
				),
				'kind'     => array(
					'type'        => 'string',
					'enum'        => array( 'live', 'test' ),
					'description' => __( 'Only live deliveries, or only test sends.', 'webhook-craft' ),
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_PER_PAGE,
				),
			)
		);
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			array(
				'items'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => self::summary_schema(),
					),
				),
				'total'       => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'page'        => array( 'type' => 'integer' ),
				'per_page'    => array( 'type' => 'integer' ),
			)
		);
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$page     = is_int( $input['page'] ?? null ) ? $input['page'] : 1;
		$per_page = is_int( $input['per_page'] ?? null ) ? $input['per_page'] : 20;
		$kind     = $input['kind'] ?? null;

		try {
			list( $summaries, $total ) = $services->history->page(
				is_int( $input['flow_id'] ?? null ) ? $input['flow_id'] : null,
				is_string( $input['status'] ?? null ) ? $input['status'] : null,
				'test' === $kind ? true : ( 'live' === $kind ? false : null ),
				$page,
				$per_page
			);
		} catch ( Throwable $failure ) {
			return AgentError::from( $failure );
		}

		return array(
			'items'       => array_map( array( self::class, 'summary' ), $summaries ),
			'total'       => $total,
			'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}
}
