<?php
/**
 * Data subjects of the site's records.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Privacy;

use WC_Order;
use WPVibes\WebhookCraft\Application\Privacy\DataSubject;
use WPVibes\WebhookCraft\Application\Privacy\SubjectResolverInterface;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;

/**
 * The data subject of each source record type (decision D68, ADR-0028):
 * - an order: its customer's user ID, or the billing email of a guest order (WooCommerce's
 *   CRUD API, so it works with both order storages);
 * - a user: the user;
 * - a comment: its author's user ID, or a guest author's email, read only for this and never
 *   offered as a field (ADR-0026 as amended by D68);
 * - a post: its author.
 *
 * A record that is gone, or has no such person, has no subject. Other types have none.
 */
final class SiteSubjects implements SubjectResolverInterface {

	/**
	 * The identity of the record's data subject, or null.
	 *
	 * @param EntityReference $entity Source record.
	 */
	public function subject( EntityReference $entity ): ?string {
		return match ( $entity->type ) {
			'order'   => self::order( $entity->id ),
			'user'    => DataSubject::user( $entity->id ),
			'comment' => self::comment( $entity->id ),
			'post'    => self::post( $entity->id ),
			default   => null,
		};
	}

	/**
	 * An order's subject; none without WooCommerce.
	 *
	 * @param int $id Order ID.
	 */
	private static function order( int $id ): ?string {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$customer = $order->get_customer_id();

		return $customer > 0 ? DataSubject::user( $customer ) : DataSubject::email( $order->get_billing_email() );
	}

	/**
	 * A comment's subject.
	 *
	 * @param int $id Comment ID.
	 */
	private static function comment( int $id ): ?string {
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}

		$user = (int) $comment->user_id;

		return $user > 0 ? DataSubject::user( $user ) : DataSubject::email( $comment->comment_author_email );
	}

	/**
	 * A post's subject: its author.
	 *
	 * @param int $id Post ID.
	 */
	private static function post( int $id ): ?string {
		$post = get_post( $id );

		return $post instanceof \WP_Post ? DataSubject::user( (int) $post->post_author ) : null;
	}
}
