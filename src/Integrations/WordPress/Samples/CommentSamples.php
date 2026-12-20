<?php
/**
 * Synthetic comment samples.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Samples;

use WPVibes\WebhookCraft\Domain\Data\DataValue;

/**
 * Synthetic comments for previews (ARCHITECTURE.md §14.2; ADR-0026), on the synthetic post of
 * `PostSamples`. They contain no real data and are never read from or written to the database.
 */
final class CommentSamples {

	public const BASIC = 'synthetic.comment.basic';

	/**
	 * The synthetic comment's ID. No comment with this ID is read.
	 */
	public const COMMENT_ID = 2042;

	/**
	 * Sample IDs with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array( self::BASIC => __( 'Sample approved comment (synthetic)', 'webhook-craft' ) );
	}

	/**
	 * The comment fields of a sample, or null for an unknown ID.
	 *
	 * @param string $sample_id Sample ID.
	 * @return array<string, DataValue>|null
	 */
	public static function fields( string $sample_id ): ?array {
		if ( self::BASIC !== $sample_id ) {
			return null;
		}

		return array(
			'comment.id'          => DataValue::integer( self::COMMENT_ID ),
			'comment.post_id'     => DataValue::integer( PostSamples::POST_ID ),
			'comment.type'        => DataValue::string( 'comment' ),
			'comment.author_name' => DataValue::string( 'Ravi' ),
			'comment.content'     => DataValue::string( 'Lovely collection. Will the linen shirts come in blue?' ),
			'comment.date'        => DataValue::datetime( '2026-03-21T14:05:00Z' ),
			'comment.status'      => DataValue::string( 'approved' ),
		);
	}
}
