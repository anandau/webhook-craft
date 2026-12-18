<?php
/**
 * Integration tests for the post published trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\PostProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\RecordingSink;

/**
 * `wp.post.published` against real WordPress posts (ARCHITECTURE.md §6.1, example B).
 */
final class PostPublishedTest extends IntegrationTestCase {

	/**
	 * Receives the events of the trigger under test.
	 *
	 * @var RecordingSink
	 */
	private RecordingSink $sink;

	/**
	 * The trigger, subscribed to a fresh recording sink.
	 */
	private function recording(): PostPublished {
		$this->sink = new RecordingSink();
		$trigger    = new PostPublished( new FixedClock() );
		$trigger->subscribe( $this->sink );

		return $trigger;
	}

	/**
	 * Inserts a post.
	 *
	 * @param array<string, mixed> $post Post fields.
	 */
	private static function insert( array $post ): int {
		$id = wp_insert_post( $post + array( 'post_title' => 'Synthetic post' ), true );
		if ( ! is_int( $id ) ) {
			self::fail( 'The post was not created.' );
		}

		return $id;
	}

	public function test_publishing_fires_once_and_updates_do_not(): void {
		$this->recording();

		$id = self::insert( array( 'post_status' => 'publish' ) );
		self::assertCount( 1, $this->sink->events );
		self::assertSame( PostPublished::ID, $this->sink->events[0]->trigger_id );
		self::assertSame( $id, $this->sink->events[0]->entities[0]->id );
		self::assertSame( 'new', $this->sink->events[0]->context['old_status']->raw() );
		self::assertSame( 'post', $this->sink->events[0]->context['post_type']->raw() );

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Edited',
			)
		);
		self::assertCount( 1, $this->sink->events, 'An update of a published post does not fire.' );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		self::assertCount( 2, $this->sink->events, 'A republish after a draft is a new event.' );
		self::assertSame( 'draft', $this->sink->events[1]->context['old_status']->raw() );
		self::assertNotSame( $this->sink->events[0]->event_id, $this->sink->events[1]->event_id );
	}

	public function test_drafts_revisions_autosaves_and_attachments_do_not_fire(): void {
		$this->recording();

		$draft    = self::insert( array( 'post_status' => 'draft' ) );
		$revision = self::insert(
			array(
				'post_status' => 'inherit',
				'post_type'   => 'revision',
				'post_parent' => $draft,
				'post_name'   => $draft . '-revision-v1',
			)
		);
		$autosave = self::insert(
			array(
				'post_status' => 'inherit',
				'post_type'   => 'revision',
				'post_parent' => $draft,
				'post_name'   => $draft . '-autosave-v1',
			)
		);
		self::assertSame( array(), $this->sink->events );

		$trigger    = new PostPublished( new FixedClock() );
		$attachment = self::insert(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			)
		);

		self::assertNull( $trigger->event( 'publish', 'inherit', get_post( $attachment ) ) );
		self::assertNull( $trigger->event( 'publish', 'draft', get_post( $revision ) ) );
		self::assertNull( $trigger->event( 'publish', 'draft', get_post( $autosave ) ) );
		self::assertNull( $trigger->event( 'publish', 'publish', get_post( $draft ) ) );
		self::assertNull( $trigger->event( 'draft', 'publish', get_post( $draft ) ) );
		self::assertNull( $trigger->event( 'publish', 'draft', null ) );
		self::assertNotNull( $trigger->event( 'publish', 'draft', get_post( $draft ) ), 'The same transition of the post itself fires.' );
	}

	public function test_post_types_default_to_posts_and_are_configurable(): void {
		$trigger = $this->recording();

		self::insert(
			array(
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);
		self::insert( array( 'post_status' => 'publish' ) );
		self::assertCount( 2, $this->sink->events );

		list( $page, $post ) = $this->sink->events;

		$none  = DataValue::object_of( array() );
		$pages = DataValue::object_of( array( 'post_types' => DataValue::list_of( array( DataValue::string( 'page' ) ) ) ) );

		self::assertFalse( $trigger->accepts( $page, $none ) );
		self::assertTrue( $trigger->accepts( $post, $none ) );
		self::assertTrue( $trigger->accepts( $page, $pages ) );
		self::assertFalse( $trigger->accepts( $post, $pages ) );
	}

	public function test_the_post_provider_reads_stored_fields(): void {
		$this->recording();

		$id = self::insert(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Synthetic [gallery] title',
				'post_name'    => 'synthetic-title',
				'post_excerpt' => '',
			)
		);

		$provider = new PostProvider();
		$context  = new ResolutionContext( $this->sink->events[0] );
		$post     = get_post( $id );
		self::assertNotNull( $post );

		self::assertSame( $id, $provider->resolve( 'post.id', $context )->raw() );
		self::assertSame( 'Synthetic [gallery] title', $provider->resolve( 'post.title', $context )->raw(), 'Raw title: no shortcodes or filters.' );
		self::assertSame( 'synthetic-title', $provider->resolve( 'post.slug', $context )->raw() );
		self::assertSame( '', $provider->resolve( 'post.excerpt', $context )->raw() );
		self::assertSame( get_permalink( $post ), $provider->resolve( 'post.permalink', $context )->raw() );
		self::assertSame( str_replace( ' ', 'T', $post->post_date_gmt ) . 'Z', $provider->resolve( 'post.published_at', $context )->raw() );
		self::assertTrue( $provider->resolve( 'post.unknown', $context )->is_missing() );

		wp_delete_post( $id, true );
		self::assertTrue( $provider->resolve( 'post.title', $context )->is_missing(), 'A deleted post resolves to missing.' );
	}
}
