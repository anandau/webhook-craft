<?php
/**
 * Comment data provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Providers;

use WP_Comment;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * `comment.*` (ARCHITECTURE.md §6.2; ADR-0026), read from the comment the event names.
 *
 * The content is the stored text, not filtered output. The author's name and the content are
 * personal data; the author's IP address and browser are never read, and the email is never a
 * field (it identifies a guest author as a delivery's data subject only; ADR-0028). The date is the
 * GMT time the comment was posted, and the status is WordPress's: approved, unapproved, spam
 * or trash.
 */
final class CommentProvider implements DataProviderInterface {

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		$personal = Sensitivity::PERSONAL;
		$standard = Sensitivity::STANDARD;

		return new ProviderDefinition(
			'comment',
			__( 'Comment', 'webhook-craft' ),
			array(
				new FieldDefinition( 'comment.id', __( 'Comment ID', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
				new FieldDefinition( 'comment.post_id', __( 'Post ID', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
				new FieldDefinition( 'comment.type', __( 'Comment type', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'comment.author_name', __( 'Author name', 'webhook-craft' ), ValueType::STRING, false, $personal ),
				new FieldDefinition( 'comment.content', __( 'Content', 'webhook-craft' ), ValueType::STRING, false, $personal ),
				new FieldDefinition( 'comment.date', __( 'Date', 'webhook-craft' ), ValueType::DATETIME, false, $standard ),
				new FieldDefinition( 'comment.status', __( 'Status', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			)
		);
	}

	/**
	 * Whether the event names a comment.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return null !== self::comment_id( $event );
	}

	/**
	 * Resolves a field; missing when the comment no longer exists.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$id      = self::comment_id( $context->event );
		$comment = null === $id ? null : get_comment( $id );
		if ( ! $comment instanceof WP_Comment ) {
			return DataValue::missing();
		}

		switch ( $field_id ) {
			case 'comment.id':
				return DataValue::integer( (int) $comment->comment_ID );
			case 'comment.post_id':
				return DataValue::integer( (int) $comment->comment_post_ID );
			case 'comment.type':
				return DataValue::string( '' === $comment->comment_type ? 'comment' : $comment->comment_type );
			case 'comment.author_name':
				return DataValue::string( $comment->comment_author );
			case 'comment.content':
				return DataValue::string( $comment->comment_content );
			case 'comment.date':
				$gmt = $comment->comment_date_gmt;

				return '' === $gmt || '0000-00-00 00:00:00' === $gmt ? DataValue::missing() : DataValue::datetime( str_replace( ' ', 'T', $gmt ) . 'Z' );
			case 'comment.status':
				$status = wp_get_comment_status( $comment );

				return is_string( $status ) && '' !== $status ? DataValue::string( $status ) : DataValue::missing();
		}

		return DataValue::missing();
	}

	/**
	 * The ID of the event's comment entity, or null.
	 *
	 * @param EventEnvelope $event Event.
	 */
	private static function comment_id( EventEnvelope $event ): ?int {
		foreach ( $event->entities as $entity ) {
			if ( 'comment' === $entity->type ) {
				return $entity->id;
			}
		}

		return null;
	}
}
