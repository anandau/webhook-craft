<?php
/**
 * The flow routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryHistory;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RecordName;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;

/**
 * Flows: list, create, read, save draft, publish, discard draft, enable, disable, delete and revisions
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
		$view     = $request->get_param( 'view' );
		$trigger  = $request->get_param( 'trigger' );
		$order    = $request->get_param( 'orderby' );

		// Drafts kept from before unpublished edits were tracked are removed once, so the list
		// and its counts do not show them as edits. A failure leaves them for the next request.
		$this->services->lifecycle->drop_published_drafts();

		list( $rows, $total ) = $this->services->flows->page(
			is_string( $search ) ? $search : '',
			is_bool( $enabled ) ? $enabled : null,
			is_string( $trigger ) && '' !== $trigger ? $trigger : null,
			is_string( $order ) ? $order : 'updated',
			$page,
			$per_page,
			is_string( $view ) ? $view : null
		);

		// Recent delivery counts are one bounded query for the page; when it fails they are
		// unknown (null) rather than wrong.
		try {
			$activity = $this->services->history->activity(
				array_map( static fn ( array $row ): int => $row[0]->id, $rows ),
				gmdate( 'Y-m-d H:i:s', time() - DeliveryHistory::RECENT_DAYS * DAY_IN_SECONDS )
			);
		} catch ( Throwable ) {
			$activity = null;
		}

		$items = array();
		foreach ( $rows as list( $flow, $revision ) ) {
			$item = self::summary( $flow, $revision );

			$item['destination_host'] = null === $revision ? null : $this->host( $revision );
			$item['deliveries']       = null === $activity ? null : array(
				'recent_days' => DeliveryHistory::RECENT_DAYS,
				'counts'      => (object) $activity[ $flow->id ]['counts'],
				'last_at'     => RestResponse::time( $activity[ $flow->id ]['last_at'] ),
				'last'        => null === $activity[ $flow->id ]['last'] ? null : array(
					'status'      => $activity[ $flow->id ]['last']['status'],
					'http_status' => $activity[ $flow->id ]['last']['http_status'],
					'at'          => RestResponse::time( $activity[ $flow->id ]['last']['at'] ),
				),
			);

			$items[] = $item;
		}

		$response = self::paged( $items, $total, $page, $per_page );

		// How many flows each tab of the list holds; unknown (null) when the count fails.
		try {
			$counts = $this->services->flows->view_counts();
		} catch ( Throwable ) {
			$counts = null;
		}

		$data = $response->get_data();
		if ( is_array( $data ) ) {
			$data['views'] = $counts;
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * The host (and port) the active revision sends to, or null when it cannot be read. The
	 * path, query and any credentials in the URL are never shown.
	 *
	 * @param RevisionRecord $revision Active revision.
	 */
	private function host( RevisionRecord $revision ): ?string {
		try {
			$url = StrictJsonDecoder::for_configuration()->decode( $this->services->flows->definition( $revision ) )->object_get( 'destination' )->object_get( 'url' )->raw();
		} catch ( Throwable ) {
			return null;
		}

		$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return null;
		}

		return $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * A page of items with its totals, in the body and in the WordPress headers.
	 *
	 * @param list<array<string, mixed>> $items    Items.
	 * @param int                        $total    Matching items in all pages.
	 * @param int                        $page     Page.
	 * @param int                        $per_page Items per page.
	 */
	private static function paged( array $items, int $total, int $page, int $per_page ): WP_REST_Response {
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

		if ( null === $request->get_param( 'definition' ) ) {
			return new WP_REST_Response( self::summary( $this->services->flows->create( $name, get_current_user_id() ), null ), 201 );
		}

		// A flow made by the add-flow wizard starts with its draft, in one write: no flow is
		// left behind without the definition when the second of two requests fails.
		$definition = RestResponse::definition( $request, 'definition' );
		if ( $definition instanceof WP_Error ) {
			return $definition;
		}

		$issues  = $this->services->lifecycle->publish_issues( $definition[0] );
		$created = $this->services->lifecycle->create_with_draft( $name, $definition[0], get_current_user_id() );

		return new WP_REST_Response( array_merge( self::summary( $created, null ), array( 'issues' => $issues ) ), 201 );
	}

	/**
	 * `POST /flows/{id}/duplicate`: a disabled copy whose draft is the flow's draft, or its
	 * published revision when it has no draft. The copy has no revision, so it sends nothing
	 * until it is published and enabled. Credentials are referenced, never copied.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function duplicate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$draft = $flow->has_draft ? $this->services->flows->draft( $flow ) : null;
		if ( null === $draft && null !== $flow->active_revision_id ) {
			$draft = $this->services->flows->definition( $this->services->flows->active_revision( $flow ) );
		}

		/* translators: %s: name of the flow that was copied. */
		$format = __( '%s (copy)', 'webhook-craft' );
		$name   = sprintf( $format, RecordName::fit( $flow->name, RecordName::MAX_BYTES - strlen( sprintf( $format, '' ) ) ) );
		$user   = get_current_user_id();
		$copy   = null === $draft ? $this->services->flows->create( $name, $user ) : $this->services->flows->create_with_draft( $name, $draft, $user );

		return new WP_REST_Response( self::summary( $copy, null ), 201 );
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
	 * `PATCH /flows/{id}`: renames, saves the draft, or both in one change. Answers with the
	 * summary built from the values written and, for a draft, its issues; the definition is
	 * read with `GET` (ADR-0019).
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

			$revision = $this->revision_before( $flow, $lock );

			return new WP_REST_Response( self::summary( $this->services->flows->rename( $flow->id, $name, $lock, get_current_user_id() ), $revision ) );
		}

		$definition = RestResponse::definition( $request, 'definition' );
		if ( $definition instanceof WP_Error ) {
			return $definition;
		}

		$revision = $this->revision_before( $flow, $lock );
		$issues   = $this->services->lifecycle->publish_issues( $definition[0] );
		$saved    = $this->services->lifecycle->save_draft( $flow->id, $definition[0], $lock, get_current_user_id(), $name );

		return new WP_REST_Response( array_merge( self::summary( $saved, $revision ), array( 'issues' => $issues ) ) );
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

		if ( $flow->lock_version !== $lock ) {
			return RestResponse::error( 'webhook_craft_flow_conflict', 409 );
		}

		$draft = $this->services->flows->draft( $flow );
		if ( null === $draft ) {
			return RestResponse::error( 'webhook_craft_no_draft', 409 );
		}

		// The response is built from what was written: once the publish is committed, no
		// further read can turn it into a failure (ADR-0015 §4, ADR-0019).
		$revision = $this->services->lifecycle->publish( $flow->id, $draft, $lock, get_current_user_id() );

		// The repository removes the draft when it is exactly what was published, which is
		// the canonical text of this draft.
		return new WP_REST_Response( self::summary( FlowRepository::published( $flow, $revision, $draft !== $this->services->lifecycle->canonical( $draft ) ), $revision ) );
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

		$revision = $this->revision_before( $flow, $lock );

		return new WP_REST_Response( self::summary( $this->services->lifecycle->enable( $flow->id, $lock, get_current_user_id() ), $revision ) );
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

		$revision = $this->revision_before( $flow, $lock );

		return new WP_REST_Response( self::summary( $this->services->lifecycle->disable( $flow->id, $lock, get_current_user_id() ), $revision ) );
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
	 * `POST /flows/{id}/discard`: drops the saved draft of a published flow, so the editor
	 * shows the published revision again. Nothing is sent, and the flow keeps sending its
	 * published revision. A flow that was never published has nothing to go back to.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function discard( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$lock = self::lock( $request );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}

		$revision = $this->revision_before( $flow, $lock );
		if ( null === $revision ) {
			return RestResponse::error( 'webhook_craft_never_published', 409 );
		}

		if ( ! $flow->has_draft ) {
			return RestResponse::error( 'webhook_craft_nothing_to_discard', 409 );
		}

		return new WP_REST_Response( self::summary( $this->services->flows->save_draft( $flow->id, null, $lock, get_current_user_id() ), $revision ) );
	}

	/**
	 * `GET /flows/{id}/revisions/{revision}`: one revision of the flow and its definition,
	 * read-only. Holds what the editor already shows to the same users.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revision_detail( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$id       = self::integer( $request->get_param( 'revision' ), 0 );
		$revision = $id > 0 ? $this->services->flows->revision( $id ) : null;
		if ( null === $revision || $revision->flow_id !== $flow->id ) {
			return RestResponse::error( 'webhook_craft_revision_not_found', 404 );
		}

		return new WP_REST_Response(
			array_merge(
				self::revision( $revision, $flow ),
				array( 'definition' => $this->services->flows->definition( $revision ) )
			)
		);
	}

	/**
	 * `GET /flows/{id}/revisions`: one page, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revisions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$flow = $this->flow( $request );
		if ( $flow instanceof WP_Error ) {
			return $flow;
		}

		$page     = self::integer( $request->get_param( 'page' ), 1 );
		$per_page = self::integer( $request->get_param( 'per_page' ), 20 );

		list( $revisions, $total ) = $this->services->flows->revisions( $flow, $page, $per_page );

		return self::paged(
			array_map( static fn ( RevisionRecord $revision ): array => self::revision( $revision, $flow ), $revisions ),
			$total,
			$page,
			$per_page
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
	 * The active revision, read before a write that keeps it. A write that succeeds with the
	 * caller's lock version changed nothing else, and revisions never change, so the response
	 * needs no read after the write.
	 *
	 * @param FlowRecord $flow Flow, as read for this request.
	 * @param int        $lock Lock version the caller read.
	 * @throws PersistenceException When the flow has changed since the caller read it, or the
	 *                              read fails (nothing is written then).
	 */
	private function revision_before( FlowRecord $flow, int $lock ): ?RevisionRecord {
		if ( $flow->lock_version !== $lock ) {
			throw new PersistenceException( 'webhook_craft_flow_conflict' );
		}

		return null === $flow->active_revision_id ? null : $this->services->flows->active_revision( $flow );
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
		$active   = null === $revision ? null : $this->services->flows->definition( $revision );
		$text     = $draft ?? $active;

		return array_merge(
			self::summary( $flow, $revision ),
			array(
				'definition'        => $text,
				'definition_source' => $source,
				// The saved draft is exactly the published revision, so there is nothing new to publish.
				'draft_published'   => null !== $draft && $draft === $active,
				'issues'            => null === $text ? array() : $this->services->lifecycle->publish_issues( $text ),
				// Where a test send of the published revision goes, for its confirmation (D37).
				'destination_host'  => null === $revision ? null : $this->host( $revision ),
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
