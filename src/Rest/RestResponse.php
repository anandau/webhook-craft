<?php
/**
 * REST errors and request decoding.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Application\Execution\PreparationException;
use WPVibes\WebhookCraft\Application\Flow\FlowPublishException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;

/**
 * Safe REST errors (ARCHITECTURE.md §13; ADR-0019): a stable code, an HTTP status, a generic
 * message and, for invalid input, structured `{code, pointer}` entries. No exception message,
 * stack, SQL, secret or URL is ever returned.
 */
final class RestResponse {

	/**
	 * HTTP status by stable code.
	 */
	private const STATUSES = array(
		'webhook_craft_flow_not_found'             => 404,
		'webhook_craft_flow_conflict'              => 409,
		'webhook_craft_flow_not_published'         => 409,
		'webhook_craft_name_invalid'               => 400,
		'webhook_craft_invalid_page'               => 400,
		'webhook_craft_vault_unavailable'          => 503,
		'webhook_craft_database_error'             => 503,
		'webhook_craft_commit_uncertain'           => 503,
		'webhook_craft_schema_not_current'         => 503,
		'webhook_craft_sample_unavailable'         => 404,
		'webhook_craft_sample_not_authorized'      => 403,
		'webhook_craft_credential_not_found'       => 404,
		'webhook_craft_credential_revoked'         => 409,
		'webhook_craft_credential_name_taken'      => 409,
		'webhook_craft_credential_busy'            => 503,
		'webhook_craft_credential_type_invalid'    => 400,
		'webhook_craft_credential_config_invalid'  => 400,
		'webhook_craft_credential_header_invalid'  => 400,
		'webhook_craft_credential_header_reserved' => 400,
		'webhook_craft_credential_secret_invalid'  => 400,
		'webhook_craft_waiting_choice_required'    => 409,
		'webhook_craft_waiting_choice_invalid'     => 400,
		'webhook_craft_origin_unavailable'         => 409,
		'webhook_craft_setting_not_saved'          => 503,
		'webhook_craft_delivery_not_found'         => 404,
		'webhook_craft_delivery_in_flight'         => 409,
		'webhook_craft_delivery_not_waiting'       => 409,
		'webhook_craft_delivery_not_replayable'    => 409,
		'webhook_craft_delivery_request_erased'    => 409,
		'webhook_craft_flow_disabled'              => 409,
		'webhook_craft_credential_unavailable'     => 409,
		'webhook_craft_destination_not_allowed'    => 409,
		'webhook_craft_idempotency_unsupported'    => 409,
		'webhook_craft_replay_conflict'            => 409,
		'webhook_craft_revision_changed'           => 409,
		'webhook_craft_replay_limit'               => 409,
		'webhook_craft_replay_mode_invalid'        => 400,
		'webhook_craft_invalid_delivery_state'     => 400,
		'webhook_craft_request_not_found'          => 409,
	);

	/**
	 * An error response.
	 *
	 * @param string $code   Stable code.
	 * @param int    $status HTTP status.
	 * @param array  $errors Structured entries.
	 * @phpstan-param list<array<string, string|int>> $errors
	 */
	public static function error( string $code, int $status, array $errors = array() ): WP_Error {
		$data = array( 'status' => $status );
		if ( array() !== $errors ) {
			$data['errors'] = $errors;
		}

		return new WP_Error( $code, self::message( $status ), $data );
	}

	/**
	 * The response for a failure. Unknown failures keep only a generic code.
	 *
	 * @param Throwable $failure Failure.
	 */
	public static function from( Throwable $failure ): WP_Error {
		if ( $failure instanceof FlowPublishException ) {
			return self::error(
				'webhook_craft_definition_invalid',
				422,
				array_map( static fn ( $error ): array => $error->to_array(), $failure->result->errors() )
			);
		}

		if ( $failure instanceof PreparationException ) {
			return self::error(
				$failure->getMessage(),
				422,
				array(
					array(
						'code'    => $failure->getMessage(),
						'pointer' => $failure->pointer,
					),
				)
			);
		}

		if ( $failure instanceof VaultException ) {
			return self::error( 'webhook_craft_vault_unavailable', 503 );
		}

		if ( $failure instanceof PersistenceException ) {
			$code = $failure->getMessage();

			return self::error( isset( self::STATUSES[ $code ] ) ? $code : 'webhook_craft_storage_error', self::STATUSES[ $code ] ?? 500 );
		}

		return self::error( 'webhook_craft_internal_error', 500 );
	}

	/**
	 * A definition sent as JSON text, decoded strictly so number literals, `{}` versus `[]`
	 * and null are kept exactly (ADR-0019).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Parameter.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{0: string, 1: DataValue}|WP_Error The text and its value.
	 */
	public static function definition( WP_REST_Request $request, string $key ): array|WP_Error {
		$text = $request->get_param( $key );
		if ( ! is_string( $text ) ) {
			return self::error( 'webhook_craft_definition_required', 400 );
		}

		try {
			return array( $text, StrictJsonDecoder::for_configuration()->decode( $text ) );
		} catch ( JsonDecodeException $e ) {
			return self::error(
				'webhook_craft_definition_unreadable',
				400,
				array(
					array(
						'code'    => $e->getMessage(),
						'pointer' => '',
						'offset'  => $e->offset,
					),
				)
			);
		}
	}

	/**
	 * A page of items with its totals, in the body and in the WordPress headers (ADR-0019).
	 *
	 * @param list<array<string, mixed>> $items    Items.
	 * @param int                        $total    Matching items in all pages.
	 * @param int                        $page     Page.
	 * @param int                        $per_page Items per page.
	 */
	public static function paged( array $items, int $total, int $page, int $per_page ): WP_REST_Response {
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$response = new WP_REST_Response(
			array(
				'items'       => $items,
				'total'       => $total,
				'total_pages' => $pages,
				'page'        => $page,
				'per_page'    => $per_page,
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );

		return $response;
	}

	/**
	 * A stored UTC time as RFC 3339, or null.
	 *
	 * @param string|null $datetime `Y-m-d H:i:s` in UTC.
	 */
	public static function time( ?string $datetime ): ?string {
		return null === $datetime ? null : str_replace( ' ', 'T', $datetime ) . 'Z';
	}

	/**
	 * A generic message for a status; clients show their own text for each code.
	 *
	 * @param int $status HTTP status.
	 */
	private static function message( int $status ): string {
		switch ( $status ) {
			case 400:
				return __( 'The request is not valid.', 'webhook-craft' );
			case 403:
				return __( 'You are not allowed to do this.', 'webhook-craft' );
			case 404:
				return __( 'Not found.', 'webhook-craft' );
			case 409:
				return __( 'This was changed elsewhere, or is not in a state that allows this.', 'webhook-craft' );
			case 422:
				return __( 'The flow definition is not valid.', 'webhook-craft' );
			case 503:
				return __( 'Webhook Craft is not available right now.', 'webhook-craft' );
			default:
				return __( 'Something went wrong.', 'webhook-craft' );
		}
	}
}
