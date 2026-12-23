<?php
/**
 * The list-flows tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use Throwable;
use WP_Error;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/list-flows`: one page of flows as safe summaries: name, state, trigger,
 * revision number, lock version and times. No definition, destination, credential or
 * delivery data (ADR-0030).
 */
final class ListFlows extends FlowAbility {

	/**
	 * Most flows per page.
	 */
	public const MAX_PER_PAGE = 50;

	/**
	 * Name.
	 */
	public function name(): string {
		return 'list-flows';
	}

	/**
	 * Reading flows.
	 */
	public function group(): string {
		return AgentSettings::READ;
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'List flows', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Lists Webhook Craft flows, newest change first or by name, with whether each is enabled, has a draft, its trigger and its lock version. Shows no destination, credential or delivery data.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'search'   => array(
					'type'        => 'string',
					'maxLength'   => 200,
					'description' => __( 'Only flows whose name contains this text.', 'webhook-craft' ),
				),
				'enabled'  => array(
					'type'        => 'boolean',
					'description' => __( 'Only enabled (true) or disabled (false) flows.', 'webhook-craft' ),
				),
				'trigger'  => Schemas::id( __( 'Only flows whose published revision uses this trigger ID.', 'webhook-craft' ) ),
				'orderby'  => array(
					'type' => 'string',
					'enum' => array( 'updated', 'name' ),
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

		try {
			list( $rows, $total ) = $services->flows->page(
				is_string( $input['search'] ?? null ) ? $input['search'] : '',
				is_bool( $input['enabled'] ?? null ) ? $input['enabled'] : null,
				is_string( $input['trigger'] ?? null ) ? $input['trigger'] : null,
				is_string( $input['orderby'] ?? null ) ? $input['orderby'] : 'updated',
				$page,
				$per_page
			);
		} catch ( Throwable $failure ) {
			return AgentError::from( $failure );
		}

		$items = array();
		foreach ( $rows as list( $flow, $revision ) ) {
			$items[] = self::summary( $flow, $revision );
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}
}
