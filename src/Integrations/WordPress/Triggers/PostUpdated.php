<?php
/**
 * Post updated trigger.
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
 * `wp.post.updated` (ARCHITECTURE.md §6.1; ADR-0026).
 *
 * - Fires on `post_updated` when an existing post is saved with a change to one of its own
 *   fields. Saving without a change, or changing only metadata (such as the block editor's
 *   second save for legacy meta boxes), does not fire. `save_post` is not used, so a save
 *   never fires twice through two hooks.
 * - Never fires for revisions, autosaves (including an autosave written to the author's own
 *   draft), attachments, the first save of a new post (from `auto-draft`), or a move into or
 *   out of the trash.
 * - Once per post in a request: the first changing save is the update; later saves of the
 *   same post in the same request (such as a plugin adjusting it) do not fire again.
 * - The flow's `post_types` option (default `["post"]`) and `statuses` option (default
 *   `["publish"]`) select the events: the post's status before and after the update must
 *   both be selected, so by default only updates of published posts fire and publishing a
 *   draft does not (that is `wp.post.published`).
 */
final class PostUpdated implements TriggerInterface, EventFilterInterface {

	public const ID = 'wp.post.updated';

	/**
	 * Post types when a flow sets none.
	 */
	public const DEFAULT_POST_TYPES = array( 'post' );

	/**
	 * Statuses when a flow sets none.
	 */
	public const DEFAULT_STATUSES = array( 'publish' );

	/**
	 * Post fields that change on every save without an edit.
	 */
	private const UNCOMPARED = array( 'post_modified', 'post_modified_gmt', 'filter' );

	/**
	 * Posts already emitted in this request.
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
			__( 'Post updated', 'webhook-craft' ),
			'An existing post is saved with a change to its own fields. By default only updates of published posts fire; publishing a draft does not. Revisions, autosaves, metadata-only saves, new posts and trash moves do not fire.',
			'wp',
			array( 'event', 'site', 'post' ),
			array(
				'type'       => 'object',
				'properties' => array(
					'post_types' => self::list_schema( 'Post types', 'Post types that fire, such as post or page; posts only when not set.', self::DEFAULT_POST_TYPES ),
					'statuses'   => self::list_schema( 'Statuses', 'Statuses the post has both before and after the update, such as publish or draft; published only when not set.', self::DEFAULT_STATUSES ),
				),
			)
		);
	}

	/**
	 * The schema of a list-of-texts option.
	 *
	 * @param string   $title       Title.
	 * @param string   $description Description.
	 * @param string[] $fallback    Default.
	 * @return array<string, mixed>
	 * @phpstan-param list<string> $fallback
	 */
	private static function list_schema( string $title, string $description, array $fallback ): array {
		return array(
			'type'        => 'array',
			'title'       => $title,
			'description' => $description,
			'items'       => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 20,
			),
			'minItems'    => 1,
			'maxItems'    => 20,
			'default'     => $fallback,
		);
	}

	/**
	 * Attaches the hook.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'post_updated',
			function ( mixed $post_id, mixed $after, mixed $before ) use ( $sink ): void {
				$event = $this->event( $after, $before, self::autosaving() );
				if ( null !== $event ) {
					$sink->emit( $event );
				}
			},
			10,
			3
		);
	}

	/**
	 * The event for a save, or null when it does not fire.
	 *
	 * @param mixed $after    The post after the save.
	 * @param mixed $before   The post before the save.
	 * @param bool  $autosave Whether the save is an autosave.
	 */
	public function event( mixed $after, mixed $before, bool $autosave = false ): ?EventEnvelope {
		if ( $autosave || ! $after instanceof WP_Post || ! $before instanceof WP_Post || $after->ID < 1 || $after->ID !== $before->ID ) {
			return null;
		}

		if ( in_array( $after->post_type, array( 'revision', 'attachment' ), true ) || wp_is_post_revision( $after ) || wp_is_post_autosave( $after ) ) {
			return null;
		}

		if ( in_array( $before->post_status, array( 'new', 'auto-draft', 'trash' ), true ) || in_array( $after->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return null;
		}

		if ( ! self::changed( $before, $after ) || isset( $this->emitted[ $after->ID ] ) ) {
			return null;
		}
		$this->emitted[ $after->ID ] = true;

		return $this->envelope( $after, $before->post_status, false );
	}

	/**
	 * Whether the flow's post types and statuses include the event's.
	 *
	 * @param EventEnvelope $event   Event.
	 * @param DataValue     $options Trigger options.
	 */
	public function accepts( EventEnvelope $event, DataValue $options ): bool {
		$types    = self::option( $options, 'post_types', self::DEFAULT_POST_TYPES );
		$statuses = self::option( $options, 'statuses', self::DEFAULT_STATUSES );
		$type     = $event->context['post_type'] ?? null;
		$old      = $event->context['old_status'] ?? null;
		$new      = $event->context['new_status'] ?? null;

		return null !== $type && null !== $old && null !== $new
			&& in_array( $type->raw(), $types, true )
			&& in_array( $old->raw(), $statuses, true )
			&& in_array( $new->raw(), $statuses, true );
	}

	/**
	 * A sample event for previews: a synthetic post, or an existing published post, as an
	 * update of a published post.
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
					'old_status' => DataValue::string( 'publish' ),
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

		return $this->envelope( $post, 'publish', true );
	}

	/**
	 * An event for a post.
	 *
	 * @param WP_Post $post       The post after the update.
	 * @param string  $old_status Its status before.
	 * @param bool    $is_sample  Whether this is a preview sample.
	 */
	private function envelope( WP_Post $post, string $old_status, bool $is_sample ): EventEnvelope {
		return new EventEnvelope(
			wp_generate_uuid4(),
			self::ID,
			$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'post', $post->ID ) ),
			array(
				'old_status' => DataValue::string( substr( $old_status, 0, 20 ) ),
				'new_status' => DataValue::string( substr( $post->post_status, 0, 20 ) ),
				'post_type'  => DataValue::string( substr( $post->post_type, 0, 20 ) ),
			),
			null,
			null,
			$is_sample
		);
	}

	/**
	 * Whether a save changed one of the post's own fields.
	 *
	 * @param WP_Post $before Before.
	 * @param WP_Post $after  After.
	 */
	private static function changed( WP_Post $before, WP_Post $after ): bool {
		$old = get_object_vars( $before );
		$new = get_object_vars( $after );
		foreach ( self::UNCOMPARED as $field ) {
			unset( $old[ $field ], $new[ $field ] );
		}

		return $old !== $new;
	}

	/**
	 * Whether WordPress is saving an autosave in this request.
	 */
	private static function autosaving(): bool {
		return defined( 'DOING_AUTOSAVE' ) && true === constant( 'DOING_AUTOSAVE' );
	}

	/**
	 * A list option's texts, or the default when the flow sets none.
	 *
	 * @param DataValue $options  Trigger options.
	 * @param string    $name     Option name.
	 * @param string[]  $fallback Default.
	 * @return list<mixed>
	 * @phpstan-param list<string> $fallback
	 */
	private static function option( DataValue $options, string $name, array $fallback ): array {
		$configured = ValueType::OBJECT === $options->type() ? $options->object_get( $name ) : DataValue::missing();
		if ( $configured->is_missing() || ValueType::LIST !== $configured->type() ) {
			return $fallback;
		}

		return array_map( static fn ( DataValue $item ): mixed => $item->raw(), $configured->list_items() );
	}
}
