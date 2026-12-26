<?php
/**
 * WordPress personal data tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Privacy;

use Throwable;
use WP_Error;
use WPVibes\WebhookCraft\Application\Privacy\DataSubject;
use WPVibes\WebhookCraft\Infrastructure\Persistence\SubjectDeliveries;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;

/**
 * The plugin's part in WordPress's personal data export and erasure, and its suggested
 * privacy policy text (ARCHITECTURE.md §12; decision D68, ADR-0028).
 *
 * - A request names an email address. Its subject is the guest with that address and, when a
 *   user has that address, that user too, so a registered customer's deliveries are found
 *   whichever identity they were recorded under.
 * - The export lists each delivery's time (in the site's time zone), event, status and
 *   whether it was a test or a replay; never its request.
 * - Erasure removes everything identifying (SubjectDeliveries). What was already sent to
 *   other services cannot be recalled, and the response says so.
 * - Without the encryption key nothing can be looked up, so both answer with an error rather
 *   than an empty result.
 * - Neither sends anything.
 */
final class PrivacyTools {

	public const ID        = 'webhook-craft';
	private const PER_PAGE = 100;

	/**
	 * Constructor.
	 *
	 * @param SubjectDeliveries $deliveries The subject's deliveries.
	 * @param Vault             $vault      Vault, for the subject hashes.
	 */
	public function __construct( private readonly SubjectDeliveries $deliveries, private readonly Vault $vault ) {
	}

	/**
	 * Registers the exporter, the eraser and the policy text.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return mixed
	 */
	public function exporters( mixed $exporters ): mixed {
		if ( is_array( $exporters ) ) {
			$exporters[ self::ID ] = array(
				'exporter_friendly_name' => __( 'Webhook Craft deliveries', 'webhook-craft' ),
				'callback'               => array( $this, 'export' ),
			);
		}

		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return mixed
	 */
	public function erasers( mixed $erasers ): mixed {
		if ( is_array( $erasers ) ) {
			$erasers[ self::ID ] = array(
				'eraser_friendly_name' => __( 'Webhook Craft deliveries', 'webhook-craft' ),
				'callback'             => array( $this, 'erase' ),
			);
		}

		return $erasers;
	}

	/**
	 * One page of the export.
	 *
	 * @param string $email Email address of the request.
	 * @param int    $page  Page, from 1.
	 * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}|WP_Error
	 */
	public function export( string $email, int $page = 1 ): array|WP_Error {
		$refs = $this->refs( $email );
		if ( null === $refs ) {
			return self::unavailable();
		}

		try {
			$rows = $this->deliveries->page( $refs, $page, self::PER_PAGE );
		} catch ( Throwable ) {
			return new WP_Error( 'webhook_craft_database_error', __( 'Webhook Craft could not read its delivery history.', 'webhook-craft' ) );
		}

		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => self::ID . '-deliveries',
				'group_label' => __( 'Webhook deliveries', 'webhook-craft' ),
				'item_id'     => self::ID . '-delivery-' . $row['uuid'],
				'data'        => array(
					array(
						'name'  => __( 'Time', 'webhook-craft' ),
						'value' => (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) strtotime( $row['created_at'] . ' UTC' ) ),
					),
					array(
						'name'  => __( 'Event', 'webhook-craft' ),
						'value' => $row['trigger_id'],
					),
					array(
						'name'  => __( 'Status', 'webhook-craft' ),
						'value' => $row['status'],
					),
					array(
						'name'  => __( 'Kind', 'webhook-craft' ),
						'value' => $row['is_test'] ? __( 'Test send', 'webhook-craft' ) : ( $row['is_replay'] ? __( 'Replay', 'webhook-craft' ) : __( 'Delivery', 'webhook-craft' ) ),
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * One step of the erasure.
	 *
	 * @param string $email Email address of the request.
	 * @param int    $page  Page, from 1; each step takes the next deliveries anyway.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}|WP_Error
	 */
	public function erase( string $email, int $page = 1 ): array|WP_Error {
		unset( $page );
		$refs = $this->refs( $email );
		if ( null === $refs ) {
			return self::unavailable();
		}

		try {
			$result = $this->deliveries->erase( $refs, self::PER_PAGE );
		} catch ( Throwable ) {
			return new WP_Error( 'webhook_craft_database_error', __( 'Webhook Craft could not erase its delivery history.', 'webhook-craft' ) );
		}

		return array(
			'items_removed'  => $result['erased'] > 0,
			'items_retained' => $result['erased'] > 0,
			'messages'       => $result['erased'] > 0 ? array( __( 'Webhook Craft removed the personal data from this person\'s webhook deliveries and cancelled any not yet sent. It keeps their times, statuses and HTTP codes without personal data. Data already sent to other services cannot be recalled.', 'webhook-craft' ) ) : array(),
			'done'           => $result['done'],
		);
	}

	/**
	 * Adds the suggested privacy policy text.
	 */
	public static function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			'Webhook Craft',
			wp_kses_post(
				'<p>' . __( 'When an event you configured happens on this site, such as an order, a new user, a comment or a published post, Webhook Craft sends the data you chose to the services you connected. It keeps an encrypted copy of each request it sends, and a history of each delivery, for the retention period you set (30 days by default).', 'webhook-craft' ) . '</p>'
				. '<p>' . __( 'Each delivery records, as a keyed hash and encrypted, whose personal data it holds: the customer or guest of an order, the user, the comment author, or the post author. This lets the site export and erase that data on request. Erasure cancels sends not yet made and removes the personal data from the history.', 'webhook-craft' ) . '</p>'
				. '<p>' . __( 'Data already sent to another service cannot be recalled by this site: list the services you connect, and what they receive, in this policy.', 'webhook-craft' ) . '</p>'
				. '<p>' . __( 'If an administrator turns on the optional AI assistant, each time they ask it for help, Webhook Craft sends the AI provider set up in Settings › Connectors their request text as typed, a description of the available triggers, fields and formatting steps, and for an existing flow its setup without its destination and authentication, with web and email addresses withheld; other text typed into the flow is sent as it is. Webhook Craft does not look up orders, users, comments, posts, delivery contents or stored credentials for this, but anything an administrator types into the request or the flow can reach the provider. It keeps a record of who asked, when, the outcome and the number of tokens used, never the text, for the retention period you set. Name the AI provider and link to its privacy policy here if you use the assistant.', 'webhook-craft' ) . '</p>'
			)
		);
	}

	/**
	 * The keyed hashes of the request's subject: the guest with the address and the user with
	 * it, under each configured key. Null when no key can compute them.
	 *
	 * @param string $email Email address.
	 * @return list<string>|null
	 */
	private function refs( string $email ): ?array {
		if ( null === $this->vault->current_key_id() && array() === $this->vault->subject_refs( 'user:1' ) ) {
			return null;
		}

		$identities = array( DataSubject::email( $email ) );
		$user       = get_user_by( 'email', $email );
		if ( $user instanceof \WP_User ) {
			$identities[] = DataSubject::user( $user->ID );
		}

		$refs = array();
		foreach ( array_filter( $identities ) as $identity ) {
			$refs = array_merge( $refs, $this->vault->subject_refs( $identity ) );
		}

		return $refs;
	}

	/**
	 * The error when no key can look anything up.
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'webhook_craft_vault_unavailable', __( 'Webhook Craft cannot search its delivery history because its encryption key is not configured.', 'webhook-craft' ) );
	}
}
