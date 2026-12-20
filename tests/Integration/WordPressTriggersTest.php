<?php
/**
 * Integration tests for the post updated, user registered and comment approved triggers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\CommentProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\UserProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\CommentSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\UserSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\CommentApproved;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostUpdated;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\UserRegistered;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\RecordingSink;

/**
 * `wp.post.updated`, `wp.user.registered` and `wp.comment.approved` against real WordPress
 * records (ARCHITECTURE.md §6.1, §6.2, §17.2; ADR-0026). Each new trigger instance stands for
 * a new request.
 */
final class WordPressTriggersTest extends IntegrationTestCase {

	/**
	 * Receives the events of the trigger under test.
	 *
	 * @var RecordingSink
	 */
	private RecordingSink $sink;

	/**
	 * A trigger subscribed to a fresh recording sink, as in a new request.
	 *
	 * @template T of PostUpdated|UserRegistered|CommentApproved
	 * @param PostUpdated|UserRegistered|CommentApproved $trigger Trigger.
	 * @return PostUpdated|UserRegistered|CommentApproved
	 * @phpstan-param T $trigger
	 * @phpstan-return T
	 */
	private function recording( PostUpdated|UserRegistered|CommentApproved $trigger ): PostUpdated|UserRegistered|CommentApproved {
		$this->sink = new RecordingSink();
		$trigger->subscribe( $this->sink );

		return $trigger;
	}

	/**
	 * Inserts a post.
	 *
	 * @param array<string, mixed> $post Post fields.
	 */
	private static function post( array $post = array() ): int {
		$defaults = array(
			'post_title'  => 'Synthetic post',
			'post_status' => 'publish',
		);
		$id       = wp_insert_post( $post + $defaults, true );
		if ( ! is_int( $id ) ) {
			self::fail( 'The post was not created.' );
		}

		return $id;
	}

	/**
	 * Inserts a comment on a post.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $comment Comment fields.
	 */
	private static function comment( int $post_id, array $comment = array() ): int {
		$id = wp_insert_comment(
			$comment + array(
				'comment_post_ID'  => $post_id,
				'comment_author'   => 'Synthetic author',
				'comment_content'  => 'Synthetic comment',
				'comment_approved' => 1,
			)
		);
		if ( ! is_int( $id ) ) {
			self::fail( 'The comment was not created.' );
		}

		return $id;
	}

	/**
	 * Updates a post's title.
	 *
	 * @param int    $id    Post ID.
	 * @param string $title Title.
	 */
	private static function retitle( int $id, string $title ): void {
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => $title,
			)
		);
	}

	/**
	 * Publishes a post through an update.
	 *
	 * @param int $id Post ID.
	 */
	private static function publish( int $id ): void {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
	}

	public function test_an_update_of_a_published_post_fires_once_and_a_new_post_does_not(): void {
		$id = self::post();

		$this->recording( new PostUpdated( new FixedClock() ) );
		self::post( array( 'post_title' => 'Another new post' ) );
		self::assertSame( array(), $this->sink->events, 'Creating a post is not an update.' );

		self::retitle( $id, 'Edited' );
		self::assertCount( 1, $this->sink->events );
		$event = $this->sink->events[0];
		self::assertSame( PostUpdated::ID, $event->trigger_id );
		self::assertSame( $id, $event->entities[0]->id );
		self::assertSame( array( 'publish', 'publish', 'post' ), array( $event->context['old_status']->raw(), $event->context['new_status']->raw(), $event->context['post_type']->raw() ) );

		self::retitle( $id, 'Edited again' );
		update_post_meta( $id, 'synthetic_key', 'value' );
		self::assertCount( 1, $this->sink->events, 'Later saves of the post in the same request do not fire again.' );

		$this->recording( new PostUpdated( new FixedClock() ) );
		self::retitle( $id, 'Edited again' );
		self::assertSame( array(), $this->sink->events, 'A save without a change does not fire.' );

		self::retitle( $id, 'Edited in a new request' );
		self::assertCount( 1, $this->sink->events, 'An update in a new request fires.' );
	}

	public function test_revisions_autosaves_attachments_and_trash_moves_do_not_fire(): void {
		$id = self::post();

		$trigger = $this->recording( new PostUpdated( new FixedClock() ) );
		wp_trash_post( $id );
		wp_untrash_post( $id );
		self::assertSame( array(), $this->sink->events, 'Moving into or out of the trash is not an update.' );

		$revision   = wp_save_post_revision( $id );
		$autosave   = self::post(
			array(
				'post_status' => 'inherit',
				'post_type'   => 'revision',
				'post_parent' => $id,
				'post_name'   => $id . '-autosave-v1',
			)
		);
		$attachment = self::post(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
			)
		);

		$before = get_post( $id );
		self::assertNotNull( $before );
		$after             = clone $before;
		$after->post_title = 'Changed';

		self::assertNull( $trigger->event( $after, $before, true ), 'An autosave of the post itself does not fire.' );
		foreach ( array( $autosave, $attachment, is_int( $revision ) ? $revision : 0 ) as $other ) {
			$post = get_post( $other );
			if ( null === $post ) {
				continue;
			}
			$changed             = clone $post;
			$changed->post_title = 'Changed';
			self::assertNull( $trigger->event( $changed, $post ), 'A revision, autosave or attachment does not fire.' );
		}
		self::assertNull( $trigger->event( $after, null ) );
		self::assertNotNull( $trigger->event( $after, $before ), 'The same change to the post itself fires.' );
	}

	public function test_post_types_and_statuses_default_to_published_posts_and_are_configurable(): void {
		$draft = self::post( array( 'post_status' => 'draft' ) );
		$page  = self::post( array( 'post_type' => 'page' ) );

		$trigger = $this->recording( new PostUpdated( new FixedClock() ) );
		self::retitle( $draft, 'Edited draft' );
		self::retitle( $page, 'Edited page' );
		self::publish( $draft );
		self::assertCount( 2, $this->sink->events, 'Publishing the draft in the same request is not a second event.' );
		list( $draft_edit, $page_edit ) = $this->sink->events;

		$none   = DataValue::object_of( array() );
		$custom = DataValue::object_of(
			array(
				'post_types' => DataValue::list_of( array( DataValue::string( 'post' ), DataValue::string( 'page' ) ) ),
				'statuses'   => DataValue::list_of( array( DataValue::string( 'draft' ), DataValue::string( 'publish' ) ) ),
			)
		);

		self::assertFalse( $trigger->accepts( $draft_edit, $none ), 'A draft edit is not a published update by default.' );
		self::assertFalse( $trigger->accepts( $page_edit, $none ), 'Pages only when selected.' );
		self::assertTrue( $trigger->accepts( $draft_edit, $custom ) );
		self::assertTrue( $trigger->accepts( $page_edit, $custom ) );

		$another    = self::post( array( 'post_status' => 'draft' ) );
		$publishing = $this->recording( new PostUpdated( new FixedClock() ) );
		self::publish( $another );
		self::assertCount( 1, $this->sink->events );
		self::assertSame( array( 'draft', 'publish' ), array( $this->sink->events[0]->context['old_status']->raw(), $this->sink->events[0]->context['new_status']->raw() ) );
		self::assertFalse( $publishing->accepts( $this->sink->events[0], $none ), 'Publishing a draft is wp.post.published, not an update.' );
	}

	public function test_a_registered_user_fires_once_with_only_the_safe_fields(): void {
		$this->recording( new UserRegistered( new FixedClock() ) );

		$id = wp_insert_user(
			array(
				'user_login'   => 'synthetic_' . wp_generate_password( 8, false ),
				'user_pass'    => wp_generate_password( 24 ),
				'user_email'   => 'synthetic-' . wp_generate_password( 6, false ) . '@example.com',
				'display_name' => 'Synthetic Person',
				'first_name'   => 'Synthetic',
				'role'         => 'subscriber',
			)
		);
		self::assertIsInt( $id );
		self::assertCount( 1, $this->sink->events );
		$event = $this->sink->events[0];
		self::assertSame( UserRegistered::ID, $event->trigger_id );
		self::assertEquals( array( new EntityReference( 'user', $id ) ), $event->entities );
		self::assertSame( 'user:' . $id, $event->dedupe_key );

		$user     = get_userdata( $id );
		$provider = new UserProvider();
		$context  = new ResolutionContext( $event );
		self::assertNotFalse( $user );
		self::assertSame( $id, $provider->resolve( 'user.id', $context )->raw() );
		self::assertSame( 'Synthetic Person', $provider->resolve( 'user.display_name', $context )->raw() );
		self::assertSame( 'Synthetic', $provider->resolve( 'user.first_name', $context )->raw() );
		self::assertTrue( $provider->resolve( 'user.last_name', $context )->is_missing(), 'An empty last name is missing.' );
		self::assertSame( $user->user_email, $provider->resolve( 'user.email', $context )->raw() );
		self::assertSame( array( 'subscriber' ), array_map( static fn ( DataValue $role ): mixed => $role->raw(), $provider->resolve( 'user.roles', $context )->list_items() ) );
		self::assertSame( str_replace( ' ', 'T', $user->user_registered ) . 'Z', $provider->resolve( 'user.registered_at', $context )->raw() );

		$fields = array_map( static fn ( $field ): string => $field->id(), $provider->definition()->fields() );
		self::assertSame( array( 'user.id', 'user.display_name', 'user.first_name', 'user.last_name', 'user.email', 'user.roles', 'user.registered_at' ), $fields );
		foreach ( array( 'user.pass', 'user.user_pass', 'user.activation_key', 'user.session_tokens', 'user._meta' ) as $secret ) {
			self::assertTrue( $provider->resolve( $secret, $context )->is_missing(), 'No password, key, session or hidden meta.' );
		}

		wp_update_user(
			array(
				'ID'        => $id,
				'last_name' => 'Later',
			)
		);
		$repeated = new UserRegistered( new FixedClock() );
		self::assertNotNull( $repeated->event( $id ) );
		self::assertNull( $repeated->event( $id ), 'A repeated hook in one request does not fire again.' );
		self::assertSame( 'user:' . $id, $event->dedupe_key, 'Across requests, the dedupe key queues it once.' );
		self::assertCount( 1, $this->sink->events, 'An update does not fire.' );
		self::assertSame( 'Later', $provider->resolve( 'user.last_name', $context )->raw() );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $id );
		self::assertTrue( $provider->resolve( 'user.email', $context )->is_missing(), 'A deleted user resolves to missing.' );
	}

	public function test_a_comment_approved_on_creation_fires_once_and_a_held_one_does_not(): void {
		$post = self::post();
		$this->recording( new CommentApproved( new FixedClock() ) );

		$approved = self::comment( $post );
		self::assertCount( 1, $this->sink->events );
		$event = $this->sink->events[0];
		self::assertSame( CommentApproved::ID, $event->trigger_id );
		self::assertEquals( array( new EntityReference( 'comment', $approved ), new EntityReference( 'post', $post ) ), $event->entities );
		self::assertArrayNotHasKey( 'old_status', $event->context );

		self::comment( $post, array( 'comment_approved' => 0 ) );
		self::comment( $post, array( 'comment_approved' => 'spam' ) );
		self::comment( $post, array( 'comment_approved' => 'trash' ) );
		self::assertCount( 1, $this->sink->events, 'Pending, spam and trashed comments do not fire.' );

		wp_set_comment_status( $approved, 'approve' );
		wp_update_comment(
			array(
				'comment_ID'      => $approved,
				'comment_content' => 'Edited',
			)
		);
		self::assertCount( 1, $this->sink->events, 'Approving or editing an approved comment does not fire again.' );
	}

	public function test_a_later_approval_fires_once_and_spam_and_trash_do_not(): void {
		$post    = self::post();
		$pending = self::comment( $post, array( 'comment_approved' => 0 ) );
		$spam    = self::comment( $post, array( 'comment_approved' => 'spam' ) );

		$this->recording( new CommentApproved( new FixedClock() ) );
		wp_spam_comment( $pending );
		wp_trash_comment( $pending );
		wp_untrash_comment( $pending );
		self::assertSame( array(), $this->sink->events, 'Spam, trash and restore are not approvals.' );

		wp_set_comment_status( $pending, 'approve' );
		self::assertCount( 1, $this->sink->events );
		self::assertSame( 'spam', $this->sink->events[0]->context['old_status']->raw(), 'Restored from the trash to spam, then approved.' );

		wp_set_comment_status( $pending, 'hold' );
		wp_set_comment_status( $pending, 'approve' );
		self::assertCount( 1, $this->sink->events, 'One approval per comment in a request.' );

		wp_update_comment(
			array(
				'comment_ID'       => $spam,
				'comment_approved' => 1,
			)
		);
		self::assertCount( 2, $this->sink->events, 'Approving through an update fires once.' );
		self::assertSame( 'spam', $this->sink->events[1]->context['old_status']->raw() );

		$this->recording( new CommentApproved( new FixedClock() ) );
		wp_set_comment_status( $pending, 'hold' );
		wp_set_comment_status( $pending, 'approve' );
		self::assertCount( 1, $this->sink->events, 'A new approval in a new request fires.' );
		self::assertSame( 'unapproved', $this->sink->events[0]->context['old_status']->raw() );
	}

	public function test_the_comment_form_fires_once_and_comment_types_are_configurable(): void {
		$post = self::post();
		wp_set_current_user( self::factory_admin() );

		$trigger = $this->recording( new CommentApproved( new FixedClock() ) );
		$id      = wp_new_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_author'       => 'Synthetic author',
				'comment_author_email' => 'author@example.com',
				'comment_author_url'   => '',
				'comment_author_IP'    => '192.0.2.1',
				'comment_agent'        => 'Synthetic agent',
				'comment_content'      => 'Posted through the form path',
				'comment_type'         => '',
				'comment_parent'       => 0,
				'user_id'              => get_current_user_id(),
			),
			true
		);
		self::assertIsInt( $id );
		self::assertCount( 1, $this->sink->events, 'wp_new_comment fires once.' );

		self::comment(
			$post,
			array(
				'comment_type'    => 'pingback',
				'comment_content' => 'Synthetic pingback',
			)
		);
		self::assertCount( 2, $this->sink->events );
		list( $comment, $pingback ) = $this->sink->events;

		$none      = DataValue::object_of( array() );
		$pingbacks = DataValue::object_of( array( 'comment_types' => DataValue::list_of( array( DataValue::string( 'pingback' ) ) ) ) );
		self::assertTrue( $trigger->accepts( $comment, $none ) );
		self::assertFalse( $trigger->accepts( $pingback, $none ), 'Comments only by default.' );
		self::assertTrue( $trigger->accepts( $pingback, $pingbacks ) );
		self::assertFalse( $trigger->accepts( $comment, $pingbacks ) );
	}

	public function test_the_comment_provider_reads_stored_fields(): void {
		$post = self::post();
		$this->recording( new CommentApproved( new FixedClock() ) );
		$id = self::comment(
			$post,
			array(
				'comment_author'       => 'Synthetic author',
				'comment_author_email' => 'author@example.com',
				'comment_author_IP'    => '192.0.2.1',
				'comment_content'      => 'Synthetic [gallery] content',
			)
		);

		$provider = new CommentProvider();
		$context  = new ResolutionContext( $this->sink->events[0] );
		$comment  = get_comment( $id );
		self::assertInstanceOf( \WP_Comment::class, $comment );

		self::assertSame( $id, $provider->resolve( 'comment.id', $context )->raw() );
		self::assertSame( $post, $provider->resolve( 'comment.post_id', $context )->raw() );
		self::assertSame( 'comment', $provider->resolve( 'comment.type', $context )->raw() );
		self::assertSame( 'Synthetic author', $provider->resolve( 'comment.author_name', $context )->raw() );
		self::assertSame( 'Synthetic [gallery] content', $provider->resolve( 'comment.content', $context )->raw(), 'Stored text: no filters.' );
		self::assertSame( str_replace( ' ', 'T', $comment->comment_date_gmt ) . 'Z', $provider->resolve( 'comment.date', $context )->raw() );
		self::assertSame( 'approved', $provider->resolve( 'comment.status', $context )->raw() );
		self::assertTrue( $provider->resolve( 'comment.author_email', $context )->is_missing(), 'No email or IP address.' );
		self::assertTrue( $provider->resolve( 'comment.author_ip', $context )->is_missing() );

		wp_delete_comment( $id, true );
		self::assertTrue( $provider->resolve( 'comment.content', $context )->is_missing(), 'A deleted comment resolves to missing.' );
	}

	public function test_samples_are_synthetic_or_existing_records_of_the_right_kind(): void {
		$post    = self::post();
		$held    = self::comment( $post, array( 'comment_approved' => 0 ) );
		$comment = self::comment( $post );
		$user    = self::factory_admin();
		$clock   = new FixedClock();

		$synthetic = ( new UserRegistered( $clock ) )->sample( SampleReference::fixture( UserSamples::BASIC ) );
		self::assertTrue( $synthetic->is_sample );
		self::assertSame( UserSamples::USER_ID, $synthetic->entities[0]->id );
		self::assertSame( $user, ( new UserRegistered( $clock ) )->sample( SampleReference::record( new EntityReference( 'user', $user ) ) )->entities[0]->id );

		$synthetic = ( new CommentApproved( $clock ) )->sample( SampleReference::fixture( CommentSamples::BASIC ) );
		self::assertSame( array( 'comment', 'post' ), array_map( static fn ( EntityReference $entity ): string => $entity->type, $synthetic->entities ) );
		self::assertSame( $comment, ( new CommentApproved( $clock ) )->sample( SampleReference::record( new EntityReference( 'comment', $comment ) ) )->entities[0]->id );

		self::assertSame( $post, ( new PostUpdated( $clock ) )->sample( SampleReference::record( new EntityReference( 'post', $post ) ) )->entities[0]->id );

		$unavailable = array(
			array( new UserRegistered( $clock ), SampleReference::record( new EntityReference( 'user', 999999 ) ) ),
			array( new UserRegistered( $clock ), SampleReference::record( new EntityReference( 'post', $post ) ) ),
			array( new CommentApproved( $clock ), SampleReference::record( new EntityReference( 'comment', $held ) ) ),
			array( new CommentApproved( $clock ), SampleReference::fixture( 'synthetic.comment.unknown' ) ),
			array( new PostUpdated( $clock ), SampleReference::record( new EntityReference( 'post', self::post( array( 'post_status' => 'draft' ) ) ) ) ),
		);
		foreach ( $unavailable as list( $trigger, $reference ) ) {
			try {
				$trigger->sample( $reference );
				self::fail( 'The sample is unavailable.' );
			} catch ( \InvalidArgumentException $e ) {
				self::assertSame( 'webhook_craft_sample_unavailable', $e->getMessage() );
			}
		}
	}

	/**
	 * A new administrator.
	 */
	private static function factory_admin(): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'synthetic_admin_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'administrator',
			)
		);
		if ( ! is_int( $id ) ) {
			self::fail( 'The user was not created.' );
		}

		return $id;
	}
}
