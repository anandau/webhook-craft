<?php
/**
 * The flow routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;

/**
 * Flows: list, create, read, save draft, publish, enable, disable, delete and revisions
 * (ARCHITECTURE.md §13; ADR-0019).
 *
 * - Every change names the `lock_version` it read; a stale one is a 409, and nothing changes.
 * - Creating makes a disabled flow without a draft. Saving a draft never validates it as a
 *   definition, but reports its issues. Publishing publishes the saved draft, and never
 *   enables. Enabling uses the active revision.
 * - Definitions are JSON text (ADR-0019). Nothing here sends a request.
 */
final class FlowsController {

	/**
	 * Constructor.
	 *
	 * @param RestServices $services Services.
	 */
	public function __construct( private readonly RestServices $services ) {
	}

	/**
	 * `GET /flows`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$page     = self::integer( $request->get_param( 'page' ), 1 );
		$per_page = self::integer( $request->get_param( 'per_page' ), 20 );
		$search   = $request->get_param( 'search' );
		$enabled  = $request->get_param( 'enabled' );
		$trigger  = $request->get_param( 'trigger' );
		$order    = $request->get_param( 'orderby' );

		list( $rows, $total ) = $this->services->flows->page(
			is_string( $search ) ? $search : '',
			is_bool( $enabled ) ? $enabled : null,
			is_string( $trigger ) && '' !== $trigger ? $trigger : null,
			is_string( $order ) ? $order : 'updated',
			$page,
			$per_page
		);

		$items = array();
		foreach ( $rows as list( $flow, $revision ) ) {
			$items[] = self::summary( $flow, $revision );
		}

		$response = new WP_REST_Response(
			array(
				'items'    => $items,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / $per_page ) ) );

		return $response;
	}

	/**
	 * `POST /flows`: a disabled flow without a draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$name = $request->get_param( 'name' );
		if ( ! is_string( $name ) ) {
			return RestResponse::error( 'webhook_craft_name_invalid', 400 );
		}

		$flow     = $this->services->flows->create( $name, get_current_user_id() );
		$response = new WP_REST_Response( $this->detail( $flow ), 201 );

		return $response;
	}

	/**
	 * `GET /flows/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );

		return $flow instanceof WP_Error ? $flow : new WP_REST_Response( $this->detail( $flow ) );
	}

	/**
	 * `PATCH /flows/{id}`: renames, saves the draft, or both in one change.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$lock = self::lock( $request );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}

		$name = $request->get_param( 'name' );
		if ( null !== $name && ! is_string( $name ) ) {
			return RestResponse::error( 'webhook_craft_name_invalid', 400 );
		}

		if ( null === $request->get_param( 'definition' ) ) {
			if ( null === $name ) {
				return RestResponse::error( 'webhook_craft_nothing_to_update', 400 );
			}

			return new WP_REST_Response( $this->detail( $this->services->flows->rename( $flow->id, $name, $lock, get_current_user_id() ) ) );
		}

		$definition = RestResponse::definition( $request, 'definition' );
		if ( $definition instanceof WP_Error ) {
			return $definition;
		}

		return new WP_REST_Response( $this->detail( $this->services->lifecycle->save_draft( $flow->id, $definition[0], $lock, get_current_user_id(), $name ) ) );
	}

	/**
	 * `POST /flows/{id}/publish`: publishes the saved draft. Never enables.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function publish( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$lock = self::lock( $request );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}

		$draft = $this->services->flows->draft( $flow );
		if ( null === $draft ) {
			return RestResponse::error( 'webhook_craft_no_draft', 409 );
		}

		$this->services->lifecycle->publish( $flow->id, $draft, $lock, get_current_user_id() );

		return $this->reread( $flow->id );
	}

	/**
	 * `POST /flows/{id}/enable`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function enable( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$lock = self::lock( $request );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}

		return new WP_REST_Response( $this->detail( $this->services->lifecycle->enable( $flow->id, $lock, get_current_user_id() ) ) );
	}

	/**
	 * `POST /flows/{id}/disable`. Waiting deliveries of a disabled flow are cancelled when
	 * their turn comes (ADR-0017).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function disable( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$lock = self::lock( $request );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}

		return new WP_REST_Response( $this->detail( $this->services->lifecycle->disable( $flow->id, $lock, get_current_user_id() ) ) );
	}

	/**
	 * `DELETE /flows/{id}`: soft delete; revisions and history are kept, and waiting
	 * deliveries are cancelled when their turn comes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$lock = self::lock( $request );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}

		$this->services->flows->delete( $flow->id, $lock, get_current_user_id() );

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $flow->id,
			)
		);
	}

	/**
	 * `GET /flows/{id}/revisions`: newest first, at most 100.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revisions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		return new WP_REST_Response(
			array(
				'items' => array_map(
					static fn ( RevisionRecord $revision ): array => self::revision( $revision, $flow ),
					$this->services->flows->revisions( $flow )
				),
			)
		);
	}

	/**
	 * The flow named in the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function flow( WP_REST_Request $request ): FlowRecord|WP_Error {
		$id   = self::integer( $request->get_param( 'id' ), 0 );
		$flow = $id > 0 ? $this->services->flows->find( $id ) : null;

		return $flow ?? RestResponse::error( 'webhook_craft_flow_not_found', 404 );
	}

	/**
	 * The flow's detail, read again.
	 *
	 * @param int $id Flow ID.
	 */
	private function reread( int $id ): WP_REST_Response|WP_Error {
		$flow = $this->services->flows->find( $id );

		return null === $flow ? RestResponse::error( 'webhook_craft_flow_not_found', 404 ) : new WP_REST_Response( $this->detail( $flow ) );
	}

	/**
	 * A flow for the editor: the summary, the draft (or else the active definition) as JSON
	 * text, and its issues.
	 *
	 * @param FlowRecord $flow Flow.
	 * @return array<string, mixed>
	 */
	private function detail( FlowRecord $flow ): array {
		$revision = null === $flow->active_revision_id ? null : $this->services->flows->active_revision( $flow );
		$draft    = $flow->has_draft ? $this->services->flows->draft( $flow ) : null;
		$source   = null === $draft ? ( null === $revision ? 'none' : 'active' ) : 'draft';
		$text     = $draft ?? ( null === $revision ? null : $this->services->flows->definition( $revision ) );

		return array_merge(
			self::summary( $flow, $revision ),
			array(
				'definition'        => $text,
				'definition_source' => $source,
				'issues'            => null === $text ? array() : $this->services->lifecycle->issues( $text ),
			)
		);
	}

	/**
	 * A flow's summary. Holds no definition, URL or secret.
	 *
	 * @param FlowRecord          $flow     Flow.
	 * @param RevisionRecord|null $revision Its active revision.
	 * @return array<string, mixed>
	 */
	private static function summary( FlowRecord $flow, ?RevisionRecord $revision ): array {
		return array(
			'id'              => $flow->id,
			'uuid'            => $flow->uuid,
			'name'            => $flow->name,
			'enabled'         => $flow->enabled,
			'has_draft'       => $flow->has_draft,
			'lock_version'    => $flow->lock_version,
			'created_at'      => self::time( $flow->created_at ),
			'updated_at'      => self::time( $flow->updated_at ),
			'active_revision' => null === $revision ? null : self::revision( $revision, $flow ),
		);
	}

	/**
	 * A revision's summary.
	 *
	 * @param RevisionRecord $revision Revision.
	 * @param FlowRecord     $flow     Its flow.
	 * @return array<string, mixed>
	 */
	private static function revision( RevisionRecord $revision, FlowRecord $flow ): array {
		return array(
			'id'             => $revision->id,
			'revision_no'    => $revision->revision_no,
			'trigger_id'     => $revision->trigger_id,
			'schema_version' => $revision->schema_version,
			'created_at'     => self::time( $revision->created_at ),
			'active'         => $flow->active_revision_id === $revision->id,
		);
	}

	/**
	 * The lock version the client read.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function lock( WP_REST_Request $request ): int|WP_Error {
		$lock = $request->get_param( 'lock_version' );

		return is_int( $lock ) && $lock >= 0 ? $lock : RestResponse::error( 'webhook_craft_lock_version_required', 400 );
	}

	/**
	 * An integer parameter, already validated by the route schema.
	 *
	 * @param mixed $value    Value.
	 * @param int   $fallback Fallback.
	 */
	private static function integer( mixed $value, int $fallback ): int {
		return is_int( $value ) ? $value : $fallback;
	}

	/**
	 * A stored UTC time as RFC 3339.
	 *
	 * @param string $datetime `Y-m-d H:i:s` in UTC.
	 */
	private static function time( string $datetime ): string {
		return str_replace( ' ', 'T', $datetime ) . 'Z';
	}
}
