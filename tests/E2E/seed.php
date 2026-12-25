<?php
/**
 * Seeds the disposable browser-test site (decision D50): one published flow and delivery
 * records in each state the admin shows, written directly. Nothing is sent: the site is not a
 * production site, so the send gate holds every delivery, and outbound HTTP is blocked.
 *
 * Load with `wp eval "require …"` on the site of .wp-env.e2e.json only. It erases the plugin's flows,
 * deliveries and credentials first, so it refuses any other site.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WPVibes\WebhookCraft\Application\Settings\AiSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;

if ( ! defined( 'WEBHOOK_CRAFT_E2E_SITE' ) || true !== constant( 'WEBHOOK_CRAFT_E2E_SITE' ) || 'local' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Refusing to seed: this is not the disposable browser-test site (WEBHOOK_CRAFT_E2E_SITE).\n" );
	exit( 1 );
}

global $wpdb;

/**
 * Stops the seed on a failed write, so the tests never run against a half-seeded site.
 *
 * @param int|bool $result Result of a $wpdb write.
 * @param string   $what   What was written.
 */
function webhook_craft_e2e_written( int|bool $result, string $what ): void {
	if ( false === $result ) {
		fwrite( STDERR, "Seed failed: {$what}.\n" );
		exit( 1 );
	}
}

foreach ( array( Schema::ATTEMPTS, Schema::DELIVERIES, Schema::REVISIONS, Schema::FLOWS, Schema::CREDENTIALS, Schema::AI_REQUESTS ) as $webhook_craft_table ) {
	webhook_craft_e2e_written( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . $webhook_craft_table ) ), 'emptying ' . $webhook_craft_table );
}
// The AI assistant starts switched off; its browser tests switch it on (Phase 7B).
AiSettings::save( false );
delete_option( 'timezone_string' );
update_option( 'timezone_string', 'Asia/Kolkata' );

wp_set_current_user( 1 );
$webhook_craft_services = Plugin::rest_services();
$webhook_craft_flow     = $webhook_craft_services->flows->create( 'Seeded post flow', 1 );
$webhook_craft_contents = file_get_contents( dirname( __DIR__ ) . '/Fixtures/flows/post-published.v1.json' );
if ( false === $webhook_craft_contents ) {
	fwrite( STDERR, "Fixture unreadable.\n" );
	exit( 1 );
}
$webhook_craft_services->lifecycle->publish( $webhook_craft_flow->id, $webhook_craft_contents, $webhook_craft_flow->lock_version, 1 );
$webhook_craft_flow_id = $webhook_craft_flow->id;
$webhook_craft_flow    = $webhook_craft_services->flows->find( $webhook_craft_flow_id );
if ( null === $webhook_craft_flow ) {
	fwrite( STDERR, "Seed failed: the flow was not saved.\n" );
	exit( 1 );
}
// Replays need an enabled flow. No post is published while the tests run, so nothing is captured.
$webhook_craft_services->lifecycle->enable( $webhook_craft_flow_id, $webhook_craft_flow->lock_version, 1 );
$webhook_craft_flow = $webhook_craft_services->flows->find( $webhook_craft_flow_id );
if ( null === $webhook_craft_flow ) {
	fwrite( STDERR, "Seed failed: the flow was not enabled.\n" );
	exit( 1 );
}

// A test send freezes a real request for the published revision; live records reuse it.
$webhook_craft_test     = $webhook_craft_services->tests->queue( $webhook_craft_flow, SampleReference::fixture( PostSamples::BASIC ) );
$webhook_craft_request  = $webhook_craft_services->deliveries->request( $webhook_craft_test );
$webhook_craft_revision = $webhook_craft_services->flows->active_revision( $webhook_craft_flow );

$webhook_craft_states = array(
	'delivered' => array( 'delivered', 200, null, 'delivered' ),
	'failed'    => array( 'failed', 500, null, 'http_error' ),
	'unknown'   => array( 'unknown', null, 'webhook_craft_timeout', 'unknown' ),
	'queued'    => array( 'queued', null, null, null ),
);

$webhook_craft_ids = array( 'flow' => $webhook_craft_flow->id );
$webhook_craft_now = gmdate( 'Y-m-d H:i:s' );

foreach ( $webhook_craft_states as $webhook_craft_name => list( $webhook_craft_status, $webhook_craft_http, $webhook_craft_error, $webhook_craft_outcome ) ) {
	list( $webhook_craft_live ) = $webhook_craft_services->deliveries->enqueue(
		new DeliverySource( $webhook_craft_revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ) ),
		$webhook_craft_request,
		null,
		'safe_only',
		5
	);

	$webhook_craft_terminal = 'queued' === $webhook_craft_status ? null : $webhook_craft_now;
	$webhook_craft_written  = $wpdb->update(
		$wpdb->prefix . Schema::DELIVERIES,
		array(
			'status'           => $webhook_craft_status,
			'attempt_count'    => null === $webhook_craft_outcome ? 0 : 1,
			'last_http_status' => $webhook_craft_http,
			'last_error_code'  => $webhook_craft_error,
			'terminal_at'      => $webhook_craft_terminal,
		),
		array( 'id' => $webhook_craft_live->id )
	);
	webhook_craft_e2e_written( $webhook_craft_written, 'the ' . $webhook_craft_name . ' delivery' );
	if ( null !== $webhook_craft_outcome ) {
		$webhook_craft_written = $wpdb->insert(
			$wpdb->prefix . Schema::ATTEMPTS,
			array(
				'delivery_id' => $webhook_craft_live->id,
				'attempt_no'  => 1,
				'started_at'  => $webhook_craft_now,
				'finished_at' => $webhook_craft_now,
				'outcome'     => $webhook_craft_outcome,
				'http_status' => $webhook_craft_http,
				'duration_ms' => 120,
				'error_code'  => $webhook_craft_error,
			)
		);
		webhook_craft_e2e_written( $webhook_craft_written, 'the ' . $webhook_craft_name . ' attempt' );
	}
	$webhook_craft_ids[ $webhook_craft_name ] = $webhook_craft_live->id;
}

// A user who may only read delivery logs, with a throwaway password made for this run.
$webhook_craft_login    = 'e2e_log_reader';
$webhook_craft_user     = get_user_by( 'login', $webhook_craft_login );
$webhook_craft_password = wp_generate_password( 24, false );
if ( false === $webhook_craft_user ) {
	$webhook_craft_user_id = wp_insert_user(
		array(
			'user_login' => $webhook_craft_login,
			'user_pass'  => $webhook_craft_password,
			'user_email' => 'e2e-log-reader@example.com',
			'role'       => 'subscriber',
		)
	);
	if ( is_wp_error( $webhook_craft_user_id ) ) {
		fwrite( STDERR, "Seed failed: the log reader was not created.\n" );
		exit( 1 );
	}
} else {
	// A user from an earlier run gets a new password and only the one plugin capability.
	$webhook_craft_user_id = $webhook_craft_user->ID;
	wp_set_password( $webhook_craft_password, $webhook_craft_user_id );
	$webhook_craft_user->set_role( 'subscriber' );
}
( new WP_User( $webhook_craft_user_id ) )->add_cap( 'webhook_craft_view_logs' );
$webhook_craft_ids['reader'] = array(
	'login'    => $webhook_craft_login,
	'password' => $webhook_craft_password,
);

// One line the browser tests read; nothing else is printed.
echo 'WEBHOOK_CRAFT_SEED=' . wp_json_encode( $webhook_craft_ids ) . "\n";
