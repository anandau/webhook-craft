<?php
/**
 * Release smoke test, step 2 (see release-support.php): publishes a post, then sends the
 * delivery it captured.
 *
 * The worker is the plugin's own, with its WordPress transport and response classifier, but
 * with a fixed DNS answer and WordPress's `pre_http_request` short-circuit, so no name is
 * looked up and nothing leaves the machine. The send gate is opened for this call only: the
 * site is not a production site.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WPVibes\WebhookCraft\Application\Execution\DeliveryWorker;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\ResponseClassifier;
use WPVibes\WebhookCraft\Application\Execution\SendGateInterface;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Http\ResolverInterface;
use WPVibes\WebhookCraft\Infrastructure\Http\WordPressTransport;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;

require __DIR__ . '/release-support.php';

global $wpdb;

$webhook_craft_post = wp_insert_post(
	array(
		'post_title'   => WEBHOOK_CRAFT_SMOKE_TITLE,
		'post_content' => 'Published by the release smoke test.',
		'post_status'  => 'publish',
		'post_author'  => 1,
	),
	true
);
if ( ! is_int( $webhook_craft_post ) ) {
	webhook_craft_smoke_fail( 'the post was not published' );
}

// The site is not a production site, so the delivery waits in the outbox.
$webhook_craft_services     = Plugin::rest_services();
list( $webhook_craft_live ) = $webhook_craft_services->history->page( null, null, false, 1, 20 );
webhook_craft_smoke_check( 1 === count( $webhook_craft_live ), 'expected one live delivery, got ' . count( $webhook_craft_live ) );
$webhook_craft_delivery = $webhook_craft_services->deliveries->find( $webhook_craft_live[0]->id );
if ( null === $webhook_craft_delivery ) {
	webhook_craft_smoke_fail( 'the delivery cannot be read' );
}
webhook_craft_smoke_check( 'wp.post.published' === $webhook_craft_delivery->trigger_id && $webhook_craft_post === $webhook_craft_delivery->source_id, 'the delivery is not for the published post' );
webhook_craft_smoke_check( DeliveryRecord::QUEUED === $webhook_craft_delivery->status, 'the delivery is not queued' );

/**
 * A fixed DNS answer: a documentation address that passes the endpoint policy.
 */
$webhook_craft_resolver = new class() implements ResolverInterface {

	/**
	 * Answers every name with one public address; nothing is looked up.
	 *
	 * @param string $host Host name.
	 * @return list<string>
	 */
	public function resolve( string $host ): array {
		unset( $host );
		return array( '93.184.216.34' );
	}
};

/**
 * The send gate, open for this call only.
 */
$webhook_craft_gate = new class() implements SendGateInterface {

	/**
	 * Sending is allowed.
	 */
	public function allows(): bool {
		return true;
	}
};

/**
 * Requests caught by the short-circuit.
 *
 * @var list<array{url: string, method: mixed, body: mixed}> $webhook_craft_sent
 */
$webhook_craft_sent = array();
add_filter(
	'pre_http_request',
	/**
	 * Catches the request and answers 204.
	 *
	 * @param mixed                $response    Earlier short-circuit, unused.
	 * @param array<string, mixed> $parsed_args Request arguments.
	 * @param string               $url         Address.
	 * @return array<string, mixed>
	 */
	static function ( mixed $response, array $parsed_args, string $url ) use ( &$webhook_craft_sent ): array {
		unset( $response );
		$webhook_craft_sent[] = array(
			'url'    => $url,
			'method' => $parsed_args['method'] ?? null,
			'body'   => $parsed_args['body'] ?? null,
		);

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 204,
				'message' => 'No Content',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

$webhook_craft_clock = new SystemClock();
$webhook_craft_vault = new Vault( MasterKeyring::from_environment() );
( new DeliveryWorker(
	new DeliveryRepository( $wpdb, $webhook_craft_vault, $webhook_craft_clock ),
	new DeliveryQueue( $wpdb, $webhook_craft_clock ),
	new FlowRepository( $wpdb, $webhook_craft_vault, $webhook_craft_clock ),
	new CredentialRepository( $wpdb, $webhook_craft_vault, $webhook_craft_clock ),
	new WordPressTransport( $webhook_craft_resolver, 'Webhook-Craft/' . WEBHOOK_CRAFT_VERSION ),
	$webhook_craft_gate,
	new ResponseClassifier(),
	new ActionSchedulerQueue(),
	$webhook_craft_clock,
	new DispatchHealth()
) )->run( $webhook_craft_delivery->id );

webhook_craft_smoke_check( 1 === count( $webhook_craft_sent ), 'expected one request, got ' . count( $webhook_craft_sent ) );
webhook_craft_smoke_check( 'https://example.com/content-index' === $webhook_craft_sent[0]['url'], 'the request went to an unexpected address' );
webhook_craft_smoke_check( 'POST' === $webhook_craft_sent[0]['method'], 'the request is not a POST' );
$webhook_craft_body = is_string( $webhook_craft_sent[0]['body'] ) ? json_decode( $webhook_craft_sent[0]['body'], true ) : null;
webhook_craft_smoke_check( is_array( $webhook_craft_body ), 'the body is not JSON' );
webhook_craft_smoke_check( 'post_published' === ( $webhook_craft_body['event'] ?? null ), 'the body lacks the event' );
webhook_craft_smoke_check( ( $webhook_craft_body['id'] ?? null ) === $webhook_craft_post, 'the body lacks the post ID' );
webhook_craft_smoke_check( WEBHOOK_CRAFT_SMOKE_TITLE === ( $webhook_craft_body['title'] ?? null ), 'the body lacks the title' );

$webhook_craft_after = $webhook_craft_services->deliveries->find( $webhook_craft_delivery->id );
if ( null === $webhook_craft_after || DeliveryRecord::DELIVERED !== $webhook_craft_after->status ) {
	webhook_craft_smoke_fail( 'the delivery is not delivered' );
}

echo "WEBHOOK_CRAFT_SMOKE=run ok\n";
