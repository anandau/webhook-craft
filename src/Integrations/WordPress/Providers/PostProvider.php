<?php
/**
 * Post data provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Providers;

use WP_Post;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * `post.*` (ARCHITECTURE.md §6.2), read from the post the event names.
 *
 * Values are the stored fields, not filtered output: the title and excerpt are the raw text
 * (no shortcodes or filters run), the excerpt is empty when none was written, the permalink
 * is WordPress's, and `post.published_at` is the GMT publication time. The author ID is
 * personal data. Content, meta and protected fields are not exposed.
 */
final class PostProvider implements DataProviderInterface {

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		$standard = Sensitivity::STANDARD;

		return new ProviderDefinition(
			'post',
			__( 'Post', 'webhook-craft' ),
			array(
				new FieldDefinition( 'post.id', __( 'Post ID', 'webhook-craft' ), ValueType::INTEGER, false, $standard ),
				new FieldDefinition( 'post.type', __( 'Post type', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'post.title', __( 'Title', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'post.slug', __( 'Slug', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'post.status', __( 'Status', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'post.permalink', __( 'Permalink', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'post.excerpt', __( 'Excerpt', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'post.author_id', __( 'Author ID', 'webhook-craft' ), ValueType::INTEGER, false, Sensitivity::PERSONAL ),
				new FieldDefinition( 'post.published_at', __( 'Published at', 'webhook-craft' ), ValueType::DATETIME, true, $standard ),
			)
		);
	}

	/**
	 * Whether the event names a post.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return null !== self::post_id( $event );
	}

	/**
	 * Resolves a field; missing when the post no longer exists.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$id   = self::post_id( $context->event );
		$post = null === $id ? null : get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return DataValue::missing();
		}

		switch ( $field_id ) {
			case 'post.id':
				return DataValue::integer( $post->ID );
			case 'post.type':
				return DataValue::string( $post->post_type );
			case 'post.title':
				return DataValue::string( $post->post_title );
			case 'post.slug':
				return DataValue::string( $post->post_name );
			case 'post.status':
				return DataValue::string( $post->post_status );
			case 'post.permalink':
				$permalink = get_permalink( $post );

				return is_string( $permalink ) ? DataValue::string( $permalink ) : DataValue::missing();
			case 'post.excerpt':
				return DataValue::string( $post->post_excerpt );
			case 'post.author_id':
				return DataValue::integer( (int) $post->post_author );
			case 'post.published_at':
				$gmt = $post->post_date_gmt;

				return '' === $gmt || '0000-00-00 00:00:00' === $gmt ? DataValue::null() : DataValue::datetime( str_replace( ' ', 'T', $gmt ) . 'Z' );
		}

		return DataValue::missing();
	}

	/**
	 * The ID of the event's post entity, or null.
	 *
	 * @param EventEnvelope $event Event.
	 */
	private static function post_id( EventEnvelope $event ): ?int {
		foreach ( $event->entities as $entity ) {
			if ( 'post' === $entity->type ) {
				return $entity->id;
			}
		}

		return null;
	}
}
