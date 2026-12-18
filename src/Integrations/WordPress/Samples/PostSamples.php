<?php
/**
 * Synthetic post samples.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Samples;

use WPVibes\WebhookCraft\Domain\Data\DataValue;

/**
 * Synthetic post records for previews (ARCHITECTURE.md §14.2; docs/UI_UX.md). They contain
 * no real data and are never read from or written to the database.
 */
final class PostSamples {

	public const BASIC = 'synthetic.post.basic';

	/**
	 * The synthetic post's ID. No post with this ID is read.
	 */
	public const POST_ID = 1042;

	/**
	 * Sample IDs with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array( self::BASIC => __( 'Sample post (synthetic)', 'webhook-craft' ) );
	}

	/**
	 * The post fields of a sample, or null for an unknown ID.
	 *
	 * @param string $sample_id Sample ID.
	 * @return array<string, DataValue>|null
	 */
	public static function fields( string $sample_id ): ?array {
		if ( self::BASIC !== $sample_id ) {
			return null;
		}

		return array(
			'post.id'           => DataValue::integer( self::POST_ID ),
			'post.type'         => DataValue::string( 'post' ),
			'post.title'        => DataValue::string( 'Spring collection is here' ),
			'post.slug'         => DataValue::string( 'spring-collection-is-here' ),
			'post.status'       => DataValue::string( 'publish' ),
			'post.permalink'    => DataValue::string( 'https://example.com/spring-collection-is-here/' ),
			'post.excerpt'      => DataValue::string( 'Twelve new pieces, available from today.' ),
			'post.author_id'    => DataValue::integer( 7 ),
			'post.published_at' => DataValue::datetime( '2026-03-20T09:30:00Z' ),
		);
	}
}
