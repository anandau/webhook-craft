<?php
/**
 * Personal data export and erasure (D68, ADR-0028).
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WP_Error;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\SubjectDeliveries;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;
use WPVibes\WebhookCraft\Infrastructure\Privacy\PrivacyTools;
use WPVibes\WebhookCraft\Infrastructure\Privacy\SiteSubjects;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Who each delivery's data is about, and the WordPress exporter and eraser built on it.
 */
final class PrivacyTest extends IntegrationTestCase {

	/**
	 * Vault over a synthetic key.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	/**
	 * Outbox.
	 *
	 * @var DeliveryRepository
	 */
	private DeliveryRepository $outbox;

	/**
	 * A published revision the deliveries belong to.
	 *
	 * @var RevisionRecord
	 */
	private RevisionRecord $revision;

	protected function setUp(): void {
		parent::setUp();

		$this->vault    = self::vault();
		$this->outbox   = new DeliveryRepository( self::wpdb(), $this->vault, new FixedClock() );
		$flows          = new FlowRepository( self::wpdb(), $this->vault, new FixedClock() );
		$flow           = $flows->create( 'Privacy', 1 );
		$this->revision = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 1, 1 );
	}

	/**
	 * A delivery of a subject's record.
	 *
	 * @param string|null $subject Identity.
	 * @param string      $type    Source type.
	 * @param int         $id      Source ID.
	 */
	private function delivery( ?string $subject, string $type = 'order', int $id = 41 ): DeliveryRecord {
		return $this->outbox->enqueue( new DeliverySource( $this->revision, wp_generate_uuid4(), 'wc.order.paid', $type, $id, hash( 'sha256', wp_generate_uuid4() ), $subject ), '{"request":"' . ( $subject ?? 'none' ) . '"}', null, 'safe_only', 5 )[0];
	}

	private function tools( ?Vault $vault = null ): PrivacyTools {
		return new PrivacyTools( new SubjectDeliveries( self::wpdb(), new FixedClock() ), $vault ?? $this->vault );
	}

	/**
	 * The export's item IDs for an address.
	 *
	 * @param string $email Address.
	 * @return list<string>
	 */
	private function exported( string $email ): array {
		$export = $this->tools()->export( $email, 1 );
		self::assertIsArray( $export );

		return array_map( static fn ( array $item ): string => $item['item_id'], $export['data'] );
	}

	private static function user( string $email ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_subject_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => $email,
			)
		);
		self::assertIsInt( $id );

		return $id;
	}

	/**
	 * A delivery's row.
	 *
	 * @param int $id Delivery ID.
	 * @return array<string, mixed>
	 */
	private static function row( int $id ): array {
		$row = self::wpdb()->get_row( (string) self::wpdb()->prepare( 'SELECT * FROM %i WHERE id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $id ), ARRAY_A );
		self::assertIsArray( $row );

		return $row;
	}

	public function test_each_source_maps_to_its_subject(): void {
		$author = self::user( 'author@example.test' );
		$member = self::user( 'member@example.test' );
		$post   = wp_insert_post(
			array(
				'post_title'  => 'Synthetic',
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
		self::assertIsInt( $post );
		$registered = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'Synthetic',
				'user_id'              => $member,
				'comment_author_email' => 'member@example.test',
			)
		);
		$guest      = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'Synthetic',
				'comment_author_email' => ' Guest.Person@Example.TEST ',
			)
		);
		$anonymous  = wp_insert_comment(
			array(
				'comment_post_ID' => $post,
				'comment_content' => 'Synthetic',
			)
		);
		self::assertIsInt( $registered );
		self::assertIsInt( $guest );
		self::assertIsInt( $anonymous );

		$subjects = new SiteSubjects();
		self::assertSame( 'user:' . $author, $subjects->subject( new EntityReference( 'post', $post ) ) );
		self::assertSame( 'user:' . $member, $subjects->subject( new EntityReference( 'user', $member ) ) );
		self::assertSame( 'user:' . $member, $subjects->subject( new EntityReference( 'comment', $registered ) ), 'A registered author is the user, not the email.' );
		self::assertSame( 'email:guest.person@example.test', $subjects->subject( new EntityReference( 'comment', $guest ) ), 'A guest is the normalized email.' );
		self::assertNull( $subjects->subject( new EntityReference( 'comment', $anonymous ) ), 'No identity, no subject.' );
		self::assertNull( $subjects->subject( new EntityReference( 'post', 999999 ) ) );
		self::assertNull( $subjects->subject( new EntityReference( 'term', 1 ) ) );
	}

	public function test_users_and_registered_and_guest_commenters_are_exported_and_erased_by_email(): void {
		$member = self::user( 'member-commenter@example.test' );
		$post   = wp_insert_post(
			array(
				'post_title'  => 'Synthetic',
				'post_status' => 'publish',
			)
		);
		self::assertIsInt( $post );
		$by_member = wp_insert_comment(
			array(
				'comment_post_ID' => $post,
				'comment_content' => 'Synthetic',
				'user_id'         => $member,
			)
		);
		$by_guest  = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'Synthetic',
				'comment_author_email' => 'guest-commenter@example.test',
			)
		);
		self::assertIsInt( $by_member );
		self::assertIsInt( $by_guest );

		$subjects = new SiteSubjects();
		$user     = $this->delivery( $subjects->subject( new EntityReference( 'user', $member ) ), 'user', $member );
		$member_c = $this->delivery( $subjects->subject( new EntityReference( 'comment', $by_member ) ), 'comment', $by_member );
		$guest_c  = $this->delivery( $subjects->subject( new EntityReference( 'comment', $by_guest ) ), 'comment', $by_guest );

		self::assertSame( array( 'webhook-craft-delivery-' . $user->uuid, 'webhook-craft-delivery-' . $member_c->uuid ), $this->exported( 'member-commenter@example.test' ) );
		self::assertSame( array( 'webhook-craft-delivery-' . $guest_c->uuid ), $this->exported( 'guest-commenter@example.test' ) );

		foreach ( array( 'member-commenter@example.test', 'guest-commenter@example.test' ) as $email ) {
			$this->tools()->erase( $email, 1 );
			self::assertSame( array(), $this->exported( $email ) );
		}
		foreach ( array( $user, $member_c, $guest_c ) as $delivery ) {
			self::assertSame( array( null, null, null ), array( self::row( $delivery->id )['request_cipher'], self::row( $delivery->id )['source_id'], self::row( $delivery->id )['data_subject_cipher'] ) );
		}
	}

	public function test_the_identity_is_stored_only_hashed_and_encrypted(): void {
		$delivery = $this->delivery( 'email:guest@example.test' );
		$row      = self::row( $delivery->id );

		self::assertSame( $this->vault->subject_ref( 'email:guest@example.test' ), $row['data_subject_ref'] );
		self::assertSame( 'email:guest@example.test', $this->vault->decrypt( (string) $row['data_subject_cipher'], DeliveryRepository::subject_context( $delivery->uuid ) ) );
		foreach ( $row as $column => $value ) {
			self::assertStringNotContainsString( 'guest@example.test', (string) $value, $column . ' holds no clear email.' );
		}
		self::assertNotSame( $this->vault->subject_ref( 'email:guest@example.test' ), self::vault()->subject_ref( 'email:guest@example.test' ), 'The hash depends on the master key.' );
	}

	public function test_the_export_finds_a_users_and_a_guests_deliveries_by_email(): void {
		$user     = self::user( 'customer@example.test' );
		$as_user  = $this->delivery( 'user:' . $user );
		$as_guest = $this->delivery( 'email:customer@example.test' );
		$this->delivery( 'email:someone-else@example.test' );
		$this->delivery( null );

		$export = $this->tools()->export( 'Customer@Example.test', 1 );
		self::assertIsArray( $export );
		self::assertTrue( $export['done'] );
		self::assertSame( array( 'webhook-craft-delivery-' . $as_user->uuid, 'webhook-craft-delivery-' . $as_guest->uuid ), $this->exported( 'Customer@Example.test' ), 'The registered user and the guest with that address, nobody else.' );
		$first = $export['data'][0] ?? null;
		self::assertNotNull( $first );
		self::assertSame( array( 'Time', 'Event', 'Status', 'Kind' ), array_column( $first['data'], 'name' ) );
		self::assertSame( array( 'wc.order.paid', DeliveryRecord::QUEUED, 'Delivery' ), array_slice( array_column( $first['data'], 'value' ), 1 ) );
		self::assertStringNotContainsString( 'request', (string) wp_json_encode( $export ), 'The request is never exported.' );

		self::assertSame( array(), $this->exported( 'nobody@example.test' ) );
	}

	public function test_the_eraser_removes_everything_identifying_and_cancels_waiting_sends(): void {
		$user     = self::user( 'erase-me@example.test' );
		$waiting  = $this->delivery( 'user:' . $user );
		$finished = $this->delivery( 'email:erase-me@example.test' );
		$test     = $this->delivery( 'user:' . $user );
		$other    = $this->delivery( 'email:keep-me@example.test' );
		self::wpdb()->update(
			self::wpdb()->prefix . Schema::DELIVERIES,
			array(
				'status'           => DeliveryRecord::DELIVERED,
				'last_http_status' => 202,
				'attempt_count'    => 1,
				'terminal_at'      => '2026-12-16 06:00:00',
			),
			array( 'id' => $finished->id )
		);
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'is_test' => 1 ), array( 'id' => $test->id ) );
		$before = self::row( $finished->id );

		$result = $this->tools()->erase( 'erase-me@example.test', 1 );
		self::assertIsArray( $result );
		self::assertSame( array( true, true, true ), array( $result['items_removed'], $result['items_retained'], $result['done'] ) );
		self::assertStringContainsString( 'cannot be recalled', implode( ' ', $result['messages'] ) );

		foreach ( array( $waiting, $finished, $test ) as $delivery ) {
			$row = self::row( $delivery->id );
			foreach ( array( 'request_cipher', 'data_subject_ref', 'data_subject_cipher', 'source_type', 'source_id' ) as $column ) {
				self::assertNull( $row[ $column ], $column . ' is erased.' );
			}
			self::assertNotSame( $delivery->dedupe_hash, $row['dedupe_hash'], 'The deduplication hash is replaced.' );
			self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', (string) $row['dedupe_hash'] );
		}

		$waited = self::row( $waiting->id );
		self::assertSame( array( DeliveryRecord::CANCELLED, SubjectDeliveries::ERASED, null ), array( $waited['status'], $waited['last_error_code'], $waited['next_attempt_at'] ) );
		self::assertNotNull( $waited['terminal_at'] );

		$kept = self::row( $finished->id );
		self::assertSame(
			array( $before['status'], $before['flow_id'], $before['revision_id'], $before['trigger_id'], $before['created_at'], $before['terminal_at'], $before['attempt_count'], $before['last_http_status'] ),
			array( $kept['status'], $kept['flow_id'], $kept['revision_id'], $kept['trigger_id'], $kept['created_at'], $kept['terminal_at'], $kept['attempt_count'], $kept['last_http_status'] ),
			'What identifies nobody is kept.'
		);

		self::assertSame( $this->vault->subject_ref( 'email:keep-me@example.test' ), self::row( $other->id )['data_subject_ref'], 'Others are untouched.' );
		self::assertSame( array(), $this->exported( 'erase-me@example.test' ), 'Nothing is found afterwards.' );
		$again = $this->tools()->erase( 'erase-me@example.test', 1 );
		self::assertIsArray( $again );
		self::assertSame( array( false, false, true, array() ), array( $again['items_removed'], $again['items_retained'], $again['done'], $again['messages'] ) );
	}

	public function test_erasure_continues_in_batches(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->delivery( 'email:many@example.test' );
		}
		$deliveries = new SubjectDeliveries( self::wpdb(), new FixedClock() );
		$refs       = $this->vault->subject_refs( 'email:many@example.test' );

		foreach ( array( array( 2, false ), array( 1, true ), array( 0, true ) ) as $expected ) {
			self::assertSame( $expected, array_values( $deliveries->erase( $refs, 2 ) ) );
		}
	}

	public function test_a_rotation_running_at_the_same_time_cannot_restore_erased_data(): void {
		$old_key  = self::key();
		$old      = self::vault( $old_key );
		$outbox   = new DeliveryRepository( self::wpdb(), $old, new FixedClock() );
		$delivery = $outbox->enqueue( new DeliverySource( $this->revision, wp_generate_uuid4(), 'wc.order.paid', 'order', 41, hash( 'sha256', 'race' ), 'email:race@example.test' ), '{"request":1}', null, 'safe_only', 5 )[0];
		$rotating = self::vault( self::key(), $old_key );

		// Erased after the rotation read the ciphertexts, before it writes them back.
		$connection = $this->connection();
		$connection->before['/^UPDATE \S*webhook_craft_deliveries\S* SET request_cipher = /'] = static function () use ( $rotating ): void {
			self::assertSame( 1, ( new SubjectDeliveries( self::wpdb(), new FixedClock() ) )->erase( $rotating->subject_refs( 'email:race@example.test' ), 10 )['erased'] );
		};
		$batch = ( new VaultRotation( $connection, $rotating ) )->reseal_batch( 100 );

		self::assertSame( array(), $connection->before, 'The erasure ran.' );
		self::assertGreaterThanOrEqual( 1, $batch['skipped'] );
		$row = self::row( $delivery->id );
		foreach ( array( 'request_cipher', 'data_subject_ref', 'data_subject_cipher' ) as $column ) {
			self::assertNull( $row[ $column ], $column . ' stays erased.' );
		}
	}

	public function test_without_a_key_the_tools_report_an_error_rather_than_nothing(): void {
		$keyless = new Vault( new MasterKeyring( null ) );

		self::assertInstanceOf( WP_Error::class, $this->tools( $keyless )->export( 'someone@example.test', 1 ) );
		self::assertInstanceOf( WP_Error::class, $this->tools( $keyless )->erase( 'someone@example.test', 1 ) );
	}

	public function test_the_tools_and_the_policy_text_are_registered(): void {
		$tools = $this->tools();
		$tools->register();

		self::assertNotFalse( has_filter( 'wp_privacy_personal_data_exporters', array( $tools, 'exporters' ) ) );
		self::assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', array( $tools, 'erasers' ) ) );
		self::assertArrayHasKey( PrivacyTools::ID, (array) $tools->exporters( array() ) );
		self::assertArrayHasKey( PrivacyTools::ID, (array) $tools->erasers( array() ) );
		self::assertNotFalse( has_action( 'admin_init', array( PrivacyTools::class, 'policy' ) ) );

		remove_filter( 'wp_privacy_personal_data_exporters', array( $tools, 'exporters' ) );
		remove_filter( 'wp_privacy_personal_data_erasers', array( $tools, 'erasers' ) );
		remove_action( 'admin_init', array( PrivacyTools::class, 'policy' ) );
	}
}
