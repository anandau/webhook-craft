<?php
/**
 * Post published trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Triggers;

use DateTimeZone;
use InvalidArgumentException;
use WP_Post;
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
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;

/**
 * `wp.post.published` (ARCHITECTURE.md §6.1, example B).
 *
 * - Fires on `transition_post_status` when a post moves from any other status to `publish`,
 *   including a republish after a draft. An update of an already published post does not
 *   fire. Revisions, autosaves and attachments never fire.
 * - The flow's `post_types` option (default `["post"]`, decision D19) selects the post types
 *   it receives.
 * - The event carries the post as an entity and the old and new statuses as context; no post
 *   data is read here.
 */
final class PostPublished implements TriggerInterface, EventFilterInterface {

	public const ID = 'wp.post.published';

	/**
	 * Post types when a flow sets none (decision D19).
	 */
	public const DEFAULT_POST_TYPES = array( 'post' );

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
			__( 'Post published', 'webhook-craft' ),
			'A post moves from any other status to publish, including a republish. Updates of published posts, revisions and autosaves do not fire.',
			'wp',
			array( 'event', 'site', 'post' ),
			array(
				'type'       => 'object',
				'properties' => array(
					'post_types' => array(
						'type'        => 'array',
						'description' => 'Post types that fire; posts only when not set.',
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 20,
						),
						'minItems'    => 1,
						'maxItems'    => 20,
						'default'     => self::DEFAULT_POST_TYPES,
					),
				),
			)
		);
	}

	/**
	 * Attaches the hook.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'transition_post_status',
			function ( mixed $new_status, mixed $old_status, mixed $post ) use ( $sink ): void {
				$event = $this->event( $new_status, $old_status, $post );
				if ( null !== $event ) {
					$sink->emit( $event );
				}
			},
			10,
			3
		);
	}

	/**
	 * The event for a status transition, or null when it does not fire.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function event( mixed $new_status, mixed $old_status, mixed $post ): ?EventEnvelope {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! is_string( $old_status ) || ! $post instanceof WP_Post ) {
			return null;
		}

		if ( $post->ID < 1 || 'revision' === $post->post_type || 'attachment' === $post->post_type || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return null;
		}

		return new EventEnvelope(
			wp_generate_uuid4(),
			self::ID,
			$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'post', $post->ID ) ),
			array(
				'old_status' => DataValue::string( substr( $old_status, 0, 20 ) ),
				'new_status' => DataValue::string( 'publish' ),
				'post_type'  => DataValue::string( substr( $post->post_type, 0, 20 ) ),
			)
		);
	}

	/**
	 * Whether the flow's post types include the event's.
	 *
	 * @param EventEnvelope $event   Event.
	 * @param DataValue     $options Trigger options.
	 */
	public function accepts( EventEnvelope $event, DataValue $options ): bool {
		$types      = self::DEFAULT_POST_TYPES;
		$configured = ValueType::OBJECT === $options->type() ? $options->object_get( 'post_types' ) : DataValue::missing();
		if ( ! $configured->is_missing() && ValueType::LIST === $configured->type() ) {
			$types = array_map( static fn ( DataValue $type ): mixed => $type->raw(), $configured->list_items() );
		}

		$post_type = $event->context['post_type'] ?? null;

		return null !== $post_type && in_array( $post_type->raw(), $types, true );
	}

	/**
	 * A sample event for previews: a synthetic post, or an existing published post. A synthetic
	 * sample's post fields come from `PostSamples`, through a catalog built for it.
	 *
	 * @param SampleReference $reference A synthetic sample or a post record.
	 * @throws InvalidArgumentException When the sample is unknown, or the record is not an
	 *                                  existing published post.
	 */
	public function sample( SampleReference $reference ): EventEnvelope {
		if ( null !== $reference->fixture_id ) {
			$fields = PostSamples::fields( $reference->fixture_id );
			if ( null === $fields ) {
				throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
			}

			return new EventEnvelope(
				wp_generate_uuid4(),
				self::ID,
				$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
				array( new EntityReference( 'post', PostSamples::POST_ID ) ),
				array(
					'old_status' => DataValue::string( 'draft' ),
					'new_status' => DataValue::string( 'publish' ),
					'post_type'  => $fields['post.type'],
				),
				null,
				null,
				true
			);
		}

		$post = null === $reference->record || 'post' !== $reference->record->type ? null : get_post( $reference->record->id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
		}

		return new EventEnvelope(
			wp_generate_uuid4(),
			self::ID,
			$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'post', $post->ID ) ),
			array(
				'old_status' => DataValue::string( 'draft' ),
				'new_status' => DataValue::string( 'publish' ),
				'post_type'  => DataValue::string( substr( $post->post_type, 0, 20 ) ),
			),
			null,
			null,
			true
		);
	}
}
