<?php
/**
 * Comment approved trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Triggers;

use DateTimeZone;
use InvalidArgumentException;
use WP_Comment;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventFilterInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\CommentSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;

/**
 * `wp.comment.approved` (ARCHITECTURE.md §6.1; ADR-0026).
 *
 * - Fires when a comment becomes approved: on `wp_insert_comment` for a comment approved as it
 *   is created, and on `transition_comment_status` for a later approval (from pending, spam or
 *   trash). A comment held for moderation, marked as spam or trashed does not fire.
 * - `wp_insert_comment` rather than ARCHITECTURE.md's `comment_post`: `comment_post` fires only
 *   for the comment form (`wp_new_comment()`), while comments created through the REST API or
 *   by plugins pass only `wp_insert_comment`, which the comment form uses too (ADR-0026).
 * - Never twice for one approval: a comment fires once per request, and only while it is
 *   approved. Approving it again after unapproving it is a new approval.
 * - The flow's `comment_types` option (default `["comment"]`) selects comment types, so
 *   pingbacks, WooCommerce order notes and product reviews fire only when selected.
 * - The event names the comment and its post, so both the comment and post fields are
 *   available.
 */
final class CommentApproved implements TriggerInterface, EventFilterInterface {

	public const ID = 'wp.comment.approved';

	/**
	 * Comment types when a flow sets none.
	 */
	public const DEFAULT_COMMENT_TYPES = array( 'comment' );

	/**
	 * Comments already emitted in this request.
	 *
	 * @var array<int, true>
	 */
	private array $emitted = array();

	/**
	 * Constructor.
	 *
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct( private readonly ClockInterface $clock ) {
	}

	/**
	 * Definition.
	 */
	public function definition(): TriggerDefinition {
		return new TriggerDefinition(
			self::ID,
			__( 'Comment approved', 'webhook-craft' ),
			'A comment becomes approved, as it is posted or later by a moderator. Pending, spam and trashed comments do not fire, and one approval fires once.',
			'wp',
			array( 'event', 'site', 'comment', 'post' ),
			array(
				'type'       => 'object',
				'properties' => array(
					'comment_types' => array(
						'type'        => 'array',
						'title'       => 'Comment types',
						'description' => 'Comment types that fire, such as comment, pingback or review; comments only when not set.',
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 20,
						),
						'minItems'    => 1,
						'maxItems'    => 20,
						'default'     => self::DEFAULT_COMMENT_TYPES,
					),
				),
			)
		);
	}

	/**
	 * Attaches the hooks.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'wp_insert_comment',
			function ( mixed $comment_id, mixed $comment ) use ( $sink ): void {
				$event = $this->inserted( $comment );
				if ( null !== $event ) {
					$sink->emit( $event );
				}
			},
			10,
			2
		);
		add_action(
			'transition_comment_status',
			function ( mixed $new_status, mixed $old_status, mixed $comment ) use ( $sink ): void {
				$event = $this->transition( $new_status, $old_status, $comment );
				if ( null !== $event ) {
					$sink->emit( $event );
				}
			},
			10,
			3
		);
	}

	/**
	 * The event for a new comment, when it was approved as it was created.
	 *
	 * @param mixed $comment Comment from the hook.
	 */
	public function inserted( mixed $comment ): ?EventEnvelope {
		return $this->approved( $comment, null );
	}

	/**
	 * The event for a status change, when it is an approval.
	 *
	 * @param mixed $new_status New status: approved, unapproved, spam or trash.
	 * @param mixed $old_status Old status.
	 * @param mixed $comment    Comment.
	 */
	public function transition( mixed $new_status, mixed $old_status, mixed $comment ): ?EventEnvelope {
		if ( 'approved' !== $new_status || ! is_string( $old_status ) || 'approved' === $old_status ) {
			return null;
		}

		return $this->approved( $comment, $old_status );
	}

	/**
	 * Whether the flow's comment types include the event's.
	 *
	 * @param EventEnvelope $event   Event.
	 * @param DataValue     $options Trigger options.
	 */
	public function accepts( EventEnvelope $event, DataValue $options ): bool {
		$types      = self::DEFAULT_COMMENT_TYPES;
		$configured = ValueType::OBJECT === $options->type() ? $options->object_get( 'comment_types' ) : DataValue::missing();
		if ( ! $configured->is_missing() && ValueType::LIST === $configured->type() ) {
			$types = array_map( static fn ( DataValue $type ): mixed => $type->raw(), $configured->list_items() );
		}

		$type = $event->context['comment_type'] ?? null;

		return null !== $type && in_array( $type->raw(), $types, true );
	}

	/**
	 * A sample event for previews: a synthetic comment on the synthetic post, or an existing
	 * approved comment.
	 *
	 * @param SampleReference $reference A synthetic sample or a comment record.
	 * @throws InvalidArgumentException When the sample is unknown, or the record is not an
	 *                                  existing approved comment.
	 */
	public function sample( SampleReference $reference ): EventEnvelope {
		if ( null !== $reference->fixture_id ) {
			$fields = CommentSamples::fields( $reference->fixture_id );
			if ( null === $fields ) {
				throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
			}

			return $this->envelope( CommentSamples::COMMENT_ID, PostSamples::POST_ID, 'comment', 'unapproved', true );
		}

		$comment = null === $reference->record || 'comment' !== $reference->record->type ? null : get_comment( $reference->record->id );
		if ( ! $comment instanceof WP_Comment || '1' !== $comment->comment_approved ) {
			throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
		}

		return $this->envelope( (int) $comment->comment_ID, (int) $comment->comment_post_ID, self::type( $comment ), 'unapproved', true );
	}

	/**
	 * The event for a comment that is approved now, once per request.
	 *
	 * @param mixed       $comment    Comment.
	 * @param string|null $old_status Old status, when it changed from one.
	 */
	private function approved( mixed $comment, ?string $old_status ): ?EventEnvelope {
		if ( ! $comment instanceof WP_Comment || '1' !== $comment->comment_approved ) {
			return null;
		}

		$id = (int) $comment->comment_ID;
		if ( $id < 1 || isset( $this->emitted[ $id ] ) ) {
			return null;
		}
		$this->emitted[ $id ] = true;

		return $this->envelope( $id, (int) $comment->comment_post_ID, self::type( $comment ), $old_status, false );
	}

	/**
	 * An event for a comment and its post.
	 *
	 * @param int         $comment_id Comment ID.
	 * @param int         $post_id    Post ID, or 0 for none.
	 * @param string      $type       Comment type.
	 * @param string|null $old_status Old status, when known.
	 * @param bool        $is_sample  Whether this is a preview sample.
	 */
	private function envelope( int $comment_id, int $post_id, string $type, ?string $old_status, bool $is_sample ): EventEnvelope {
		$entities = array( new EntityReference( 'comment', $comment_id ) );
		if ( $post_id > 0 ) {
			$entities[] = new EntityReference( 'post', $post_id );
		}

		$context = array(
			'new_status'   => DataValue::string( 'approved' ),
			'comment_type' => DataValue::string( substr( $type, 0, 20 ) ),
		);
		if ( null !== $old_status ) {
			$context['old_status'] = DataValue::string( substr( $old_status, 0, 20 ) );
		}

		return new EventEnvelope(
			wp_generate_uuid4(),
			self::ID,
			$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
			$entities,
			$context,
			null,
			null,
			$is_sample
		);
	}

	/**
	 * A comment's type; comments saved before WordPress 5.5 have an empty type.
	 *
	 * @param WP_Comment $comment Comment.
	 */
	private static function type( WP_Comment $comment ): string {
		return '' === $comment->comment_type ? 'comment' : $comment->comment_type;
	}
}
