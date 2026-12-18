<?php
/**
 * Credentials routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Domain\Credential\CredentialRules;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;

/**
 * `/credentials` (ARCHITECTURE.md §12, §13, §14.4; ADR-0020). Secrets are write-only: no
 * response, error or list carries one. Revoking blocks the credential's waiting deliveries.
 */
final class CredentialsController {

	/**
	 * Waiting deliveries blocked per query after a revocation.
	 */
	private const BLOCK_BATCH = 500;

	/**
	 * Constructor.
	 *
	 * @param RestServices $services Services.
	 */
	public function __construct( private readonly RestServices $services ) {
	}

	/**
	 * `GET /credentials`: one page, newest first, with how many enabled flows use each.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$status   = $request->get_param( 'status' );
		$page     = $request->get_param( 'page' );
		$per_page = $request->get_param( 'per_page' );
		$page     = is_int( $page ) ? $page : 1;
		$per_page = is_int( $per_page ) ? $per_page : 20;

		list( $records, $total ) = $this->services->credentials->page( is_string( $status ) ? $status : 'active', $page, $per_page );

		// Counting reads every enabled flow's definition; when one cannot be read, the counts
		// are unknown rather than wrong.
		try {
			$references = $this->services->references->counts();
		} catch ( Throwable ) {
			$references = null;
		}

		$items = array();
		foreach ( $records as $record ) {
			$items[] = self::summary( $record, null === $references ? null : ( $references[ $record->uuid ] ?? 0 ) );
		}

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
	 * `POST /credentials`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$name   = $request->get_param( 'name' );
		$type   = $request->get_param( 'type' );
		$type   = is_string( $type ) ? CredentialType::tryFrom( $type ) : null;
		$config = $request->get_param( 'public_config' );
		if ( ! is_string( $name ) ) {
			return RestResponse::error( 'webhook_craft_name_invalid', 400 );
		}

		if ( null === $type ) {
			return RestResponse::error( 'webhook_craft_credential_type_invalid', 400 );
		}

		if ( null !== $config && ! is_array( $config ) ) {
			return RestResponse::error( 'webhook_craft_credential_config_invalid', 400 );
		}

		$secret = self::secret( $request, $type );
		if ( $secret instanceof WP_Error ) {
			return $secret;
		}

		$record = $this->services->credentials->create( $name, $type, $config ?? array(), $secret, get_current_user_id() );

		return new WP_REST_Response( self::summary( $record, 0 ), 201 );
	}

	/**
	 * `PATCH /credentials/{id}`: replaces the secret. Waiting retries use the new one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function rotate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$credential = $this->credential( $request );
		if ( $credential instanceof WP_Error ) {
			return $credential;
		}

		$secret = self::secret( $request, $credential->type );
		if ( $secret instanceof WP_Error ) {
			return $secret;
		}

		return new WP_REST_Response( self::summary( $this->services->credentials->rotate_secret( $credential->id, $secret ), null ) );
	}

	/**
	 * `DELETE /credentials/{id}`: revokes it permanently and blocks its waiting deliveries.
	 * Deliveries it did not reach are blocked by the worker when their turn comes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$credential = $this->credential( $request );
		if ( $credential instanceof WP_Error ) {
			return $credential;
		}

		$revoked = $this->services->credentials->revoke( $credential->id );

		$blocked = 0;
		try {
			do {
				$closed   = $this->services->queue->close_all_waiting( DeliveryRecord::BLOCKED, 'webhook_craft_credential_revoked', $revoked->id, self::BLOCK_BATCH );
				$blocked += $closed;
			} while ( self::BLOCK_BATCH === $closed );
		} catch ( Throwable ) {
			$blocked = null;
		}

		return new WP_REST_Response( array_merge( self::summary( $revoked, null ), array( 'blocked_deliveries' => $blocked ) ) );
	}

	/**
	 * The credential named in the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function credential( WP_REST_Request $request ): CredentialRecord|WP_Error {
		$id         = $request->get_param( 'id' );
		$credential = is_int( $id ) && $id > 0 ? $this->services->credentials->find( $id ) : null;

		return $credential ?? RestResponse::error( 'webhook_craft_credential_not_found', 404 );
	}

	/**
	 * The secret members, in the type's order. Their values are checked by the repository.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param CredentialType  $type    Type.
	 * @return array<string, mixed>|WP_Error
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function secret( WP_REST_Request $request, CredentialType $type ): array|WP_Error {
		$given   = $request->get_param( 'secret' );
		$members = CredentialRules::secret_members( $type );
		if ( ! is_array( $given ) || count( $given ) !== count( $members ) ) {
			return RestResponse::error( 'webhook_craft_credential_secret_invalid', 400 );
		}

		$secret = array();
		foreach ( $members as $member ) {
			if ( ! array_key_exists( $member, $given ) ) {
				return RestResponse::error( 'webhook_craft_credential_secret_invalid', 400 );
			}

			$secret[ $member ] = $given[ $member ];
		}

		return $secret;
	}

	/**
	 * A credential's summary: never its secret.
	 *
	 * @param CredentialRecord $record     Credential.
	 * @param int|null         $references Enabled flows that use it, when known.
	 * @return array<string, mixed>
	 */
	private static function summary( CredentialRecord $record, ?int $references ): array {
		return array(
			'id'         => $record->id,
			'uuid'       => $record->uuid,
			'name'       => $record->name,
			'type'       => $record->type->value,
			'header'     => $record->public_config['header'] ?? null,
			'active'     => $record->is_active(),
			'created_at' => RestResponse::time( $record->created_at ),
			'updated_at' => RestResponse::time( $record->updated_at ),
			'revoked_at' => RestResponse::time( $record->revoked_at ),
			'references' => $references,
		);
	}
}
