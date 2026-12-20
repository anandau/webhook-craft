<?php
/**
 * The preview and sample routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use WP_Comment;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Registry\StableId;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\WooCommerce\OrderAccess;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostUpdated;

/**
 * `POST /preview` and `GET /samples` (ARCHITECTURE.md §13; ADR-0019). A preview never
 * persists, enqueues or sends anything. A real record is used only when the user may read it:
 * `read_post` for a post, `edit_user` for a user, `edit_comment` for a comment (ADR-0026), and
 * WooCommerce's order-editing capabilities for an order (ADR-0025). Its personal values are
 * shown only with `webhook_craft_view_sensitive`.
 */
final class PreviewController {

	/**
	 * Most real records listed as samples.
	 */
	public const MAX_RECORD_SAMPLES = 10;

	/**
	 * Constructor.
	 *
	 * @param RestServices $services Services.
	 */
	public function __construct( private readonly RestServices $services ) {
	}

	/**
	 * `POST /preview`: a definition sent as JSON text, or a flow's saved draft (else its
	 * active definition), against a sample.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$definition = $this->definition( $request );
		if ( $definition instanceof WP_Error ) {
			return $definition;
		}

		$sample = self::sample( $request );
		if ( $sample instanceof WP_Error ) {
			return $sample;
		}

		$reveal = true === $request->get_param( 'reveal' );
		if ( $reveal && ! current_user_can( Capabilities::VIEW_SENSITIVE ) ) {
			return RestResponse::error( 'webhook_craft_reveal_not_authorized', 403 );
		}

		return new WP_REST_Response( $this->services->preview->run( $definition, $sample, $reveal ) );
	}

	/**
	 * `GET /samples?trigger=`: synthetic samples first, then a few recent records of the
	 * trigger's kind that the user may use: published posts by ID and title, orders, users and
	 * approved comments by ID only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function samples( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$trigger    = $request->get_param( 'trigger' );
		$definition = is_string( $trigger ) ? $this->services->catalog->trigger( $trigger ) : null;
		if ( ! is_string( $trigger ) || null === $definition ) {
			return RestResponse::error( 'webhook_craft_trigger_unavailable', 404 );
		}

		$items = array();
		foreach ( $this->services->samples[ $trigger ] ?? array() as $id => $label ) {
			$items[] = array(
				'kind'  => 'synthetic',
				'id'    => $id,
				'label' => $label,
			);
		}

		if ( in_array( 'order', $definition->provider_ids(), true ) ) {
			foreach ( OrderAccess::recent( self::MAX_RECORD_SAMPLES ) as $order ) {
				$items[] = array(
					'kind'  => 'record',
					'type'  => 'order',
					'id'    => $order['id'],
					'label' => $order['label'],
				);
			}
		}

		if ( in_array( 'user', $definition->provider_ids(), true ) ) {
			$users = get_users(
				array(
					'orderby' => array(
						'registered' => 'DESC',
						'ID'         => 'DESC',
					),
					'number'  => self::MAX_RECORD_SAMPLES,
					'fields'  => 'ID',
				)
			);
			foreach ( $users as $user_id ) {
				$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
				if ( $user_id > 0 && current_user_can( 'edit_user', $user_id ) ) {
					$items[] = array(
						'kind'  => 'record',
						'type'  => 'user',
						'id'    => $user_id,
						/* translators: %d: user ID. */
						'label' => sprintf( __( 'User #%d', 'webhook-craft' ), $user_id ),
					);
				}
			}
		}

		if ( in_array( 'comment', $definition->provider_ids(), true ) ) {
			$comments = get_comments(
				array(
					'status'  => 'approve',
					'number'  => self::MAX_RECORD_SAMPLES,
					'orderby' => 'comment_date_gmt',
					'order'   => 'DESC',
				)
			);
			foreach ( is_array( $comments ) ? $comments : array() as $comment ) {
				if ( $comment instanceof WP_Comment && current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
					$items[] = array(
						'kind'  => 'record',
						'type'  => 'comment',
						'id'    => (int) $comment->comment_ID,
						/* translators: 1: comment ID, 2: post ID. */
						'label' => sprintf( __( 'Comment #%1$d on post #%2$d', 'webhook-craft' ), (int) $comment->comment_ID, (int) $comment->comment_post_ID ),
					);
				}
			}
		}

		if ( PostPublished::ID === $trigger || PostUpdated::ID === $trigger ) {
			$search    = $request->get_param( 'search' );
			$post_type = $request->get_param( 'post_type' );
			$posts     = get_posts(
				array(
					'post_type'        => is_string( $post_type ) ? $post_type : 'post',
					'post_status'      => 'publish',
					'posts_per_page'   => self::MAX_RECORD_SAMPLES,
					's'                => is_string( $search ) ? $search : '',
					'orderby'          => 'date',
					'order'            => 'DESC',
					'suppress_filters' => false,
					'no_found_rows'    => true,
				)
			);

			foreach ( $posts as $post ) {
				if ( $post instanceof WP_Post && current_user_can( 'read_post', $post->ID ) ) {
					$items[] = array(
						'kind'  => 'record',
						'type'  => 'post',
						'id'    => $post->ID,
						'label' => '' === $post->post_title ? '#' . $post->ID : $post->post_title,
					);
				}
			}
		}

		return new WP_REST_Response( array( 'items' => $items ) );
	}

	/**
	 * The definition to preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function definition( WP_REST_Request $request ): DataValue|WP_Error {
		if ( null !== $request->get_param( 'definition' ) ) {
			$decoded = RestResponse::definition( $request, 'definition' );

			return $decoded instanceof WP_Error ? $decoded : $decoded[1];
		}

		// A stored flow is previewed at the version the caller read (ARCHITECTURE.md §13): its
		// definition is read between two reads of the same lock version, so a change made
		// meanwhile is a conflict, never another editor's definition.
		$lock = $request->get_param( 'lock_version' );
		if ( ! is_int( $lock ) || $lock < 0 ) {
			return RestResponse::error( 'webhook_craft_lock_version_required', 400 );
		}

		$id   = $request->get_param( 'flow_id' );
		$flow = is_int( $id ) && $id > 0 ? $this->services->flows->find( $id ) : null;
		if ( null === $flow ) {
			return RestResponse::error( 'webhook_craft_flow_not_found', 404 );
		}

		if ( $flow->lock_version !== $lock ) {
			return RestResponse::error( 'webhook_craft_flow_conflict', 409 );
		}

		$text = $flow->has_draft ? $this->services->flows->draft( $flow ) : null;
		if ( null === $text && null !== $flow->active_revision_id ) {
			$text = $this->services->flows->definition( $this->services->flows->active_revision( $flow ) );
		}

		$after = $this->services->flows->find( $flow->id );
		if ( null === $after || $after->lock_version !== $lock ) {
			return RestResponse::error( 'webhook_craft_flow_conflict', 409 );
		}

		if ( null === $text ) {
			return RestResponse::error( 'webhook_craft_no_definition', 409 );
		}

		return StrictJsonDecoder::for_configuration()->decode( $text );
	}

	/**
	 * The sample: a synthetic sample ID, or a record the user may use.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function sample( WP_REST_Request $request ): SampleReference|WP_Error {
		$sample = $request->get_param( 'sample' );
		if ( ! is_array( $sample ) ) {
			return RestResponse::error( 'webhook_craft_sample_required', 400 );
		}

		$synthetic = $sample['synthetic'] ?? null;
		if ( is_string( $synthetic ) && StableId::is_namespaced( $synthetic ) ) {
			return SampleReference::fixture( $synthetic );
		}

		$type = $sample['type'] ?? null;
		$id   = $sample['id'] ?? null;
		if ( ! in_array( $type, array( 'post', 'order', 'user', 'comment' ), true ) || ! is_int( $id ) || $id < 1 ) {
			return RestResponse::error( 'webhook_craft_sample_required', 400 );
		}

		if ( 'order' === $type ) {
			if ( null !== WooCommerceSupport::unavailable_reason() || ! OrderAccess::can_use( $id ) ) {
				return RestResponse::error( 'webhook_craft_sample_not_authorized', 403 );
			}

			return SampleReference::record( new EntityReference( 'order', $id ) );
		}

		$capability = match ( $type ) {
			'user'    => 'edit_user',
			'comment' => 'edit_comment',
			default   => 'read_post',
		};
		if ( ! current_user_can( $capability, $id ) ) {
			return RestResponse::error( 'webhook_craft_sample_not_authorized', 403 );
		}

		return SampleReference::record( new EntityReference( $type, $id ) );
	}
}
