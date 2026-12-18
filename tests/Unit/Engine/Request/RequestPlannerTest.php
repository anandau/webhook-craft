<?php
/**
 * Tests for the request planner and body serializers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Request;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use stdClass;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Engine\Request\BodySerializer;
use WPVibes\WebhookCraft\Engine\Request\RequestPlan;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanException;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanner;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Request planning from compiled flows, and the body serializers.
 *
 * @covers \WPVibes\WebhookCraft\Engine\Request\RequestPlanner
 * @covers \WPVibes\WebhookCraft\Engine\Request\BodySerializer
 * @covers \WPVibes\WebhookCraft\Engine\Payload\FlowCompiler
 */
final class RequestPlannerTest extends TestCase {

	private const FLOW     = 'tests/Fixtures/flows/order-pilot.v1.json';
	private const JSON_OUT = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

	/**
	 * The pilot flow as stdClass objects.
	 */
	private static function pilot_flow(): stdClass {
		$flow = json_decode( PilotCatalog::fixture( self::FLOW ), false, 512, JSON_THROW_ON_ERROR );
		self::assertInstanceOf( stdClass::class, $flow );

		return $flow;
	}

	/**
	 * A flow as a definition value.
	 *
	 * @param stdClass $flow Flow.
	 */
	private static function definition( stdClass $flow ): DataValue {
		return StrictJsonDecoder::for_configuration()->decode( json_encode( $flow, self::JSON_OUT ) );
	}

	/**
	 * Compiles and plans a flow against the pilot order.
	 *
	 * @param stdClass $flow     Flow.
	 * @param array    $reserved Credential header names.
	 * @phpstan-param list<string> $reserved
	 */
	private static function plan( stdClass $flow, array $reserved = array() ): RequestPlan {
		$definition = self::definition( $flow );
		$catalog    = PilotCatalog::runtime();
		$context    = EvaluationContext::create( new FixedClock(), 'en_IN', new DateTimeZone( 'Asia/Kolkata' ) );
		$result     = ( new FlowCompiler( $catalog->catalog ) )->compile( $definition, new ResolutionContext( PilotCatalog::order_event( 'wc.order.submitted' ) ), $context );

		return RequestPlanner::plan( $definition, $result, $reserved );
	}

	/**
	 * The `code@pointer` of a failing plan.
	 *
	 * @param stdClass $flow     Flow.
	 * @param array    $reserved Credential header names.
	 * @phpstan-param list<string> $reserved
	 */
	private static function failure( stdClass $flow, array $reserved = array() ): string {
		try {
			self::plan( $flow, $reserved );
		} catch ( RequestPlanException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( 'The plan did not fail.' );
	}

	/**
	 * A literal node.
	 *
	 * @param mixed $value Value.
	 */
	private static function literal( mixed $value ): stdClass {
		return (object) array(
			'kind'  => 'literal',
			'value' => $value,
		);
	}

	/**
	 * An object node of literal entries.
	 *
	 * @param array<string, mixed> $entries Entries.
	 */
	private static function object( array $entries ): stdClass {
		$list = array();
		foreach ( $entries as $key => $value ) {
			$list[] = (object) array(
				'key'   => (string) $key,
				'value' => $value instanceof stdClass ? $value : self::literal( $value ),
			);
		}

		return (object) array(
			'kind'    => 'object',
			'entries' => $list,
		);
	}

	public function test_the_pilot_flow_plans_its_exact_json_body(): void {
		$flow = self::pilot_flow();
		$plan = self::plan( $flow );

		$definition = self::definition( $flow );
		$context    = EvaluationContext::create( new FixedClock(), 'en_IN', new DateTimeZone( 'Asia/Kolkata' ) );
		$expected   = ( new FlowCompiler( PilotCatalog::runtime()->catalog ) )->compile( $definition, new ResolutionContext( PilotCatalog::order_event( 'wc.order.submitted' ) ), $context );

		self::assertSame( 'POST', $plan->method );
		self::assertSame( 'https://example.com/webhook', $plan->url );
		self::assertSame( array(), $plan->headers );
		self::assertSame( BodySerializer::JSON_TYPE, $plan->content_type );
		self::assertSame( JsonSerializer::for_payloads()->serialize( $expected->payload() ), $plan->body );
		self::assertSame( 'none', $plan->authentication );
		self::assertNull( $plan->credential );
		self::assertSame( 15, $plan->timeout_seconds );
	}

	public function test_query_values_are_compiled_and_appended(): void {
		$flow = self::pilot_flow();

		$flow->destination->url   = 'https://example.com/webhook?v=2';
		$flow->destination->query = array(
			(object) array(
				'key'   => 'source',
				'value' => self::literal( 'word press' ),
			),
			(object) array(
				'key'   => 'order',
				'value' => (object) array(
					'kind' => 'field',
					'ref'  => 'order.number',
				),
			),
		);

		self::assertSame( 'https://example.com/webhook?v=2&source=word%20press&order=1042', self::plan( $flow )->url );
	}

	public function test_form_bodies_are_flat_and_rfc3986_encoded(): void {
		$flow = self::pilot_flow();

		$flow->destination->body_format = 'form';
		$flow->payload                  = self::object(
			array(
				'name'  => 'Ram & Shyam',
				'flag'  => true,
				'none'  => null,
				'count' => 12,
			)
		);

		$plan = self::plan( $flow );
		self::assertSame( 'name=Ram%20%26%20Shyam&flag=true&none=&count=12', $plan->body );
		self::assertSame( BodySerializer::FORM_TYPE, $plan->content_type );

		$flow->payload = self::object( array( 'nested' => self::object( array( 'a' => 1 ) ) ) );
		self::assertSame( 'webhook_craft_form_body_not_flat@/payload', self::failure( $flow ) );
	}

	public function test_text_bodies_may_set_a_text_media_type(): void {
		$flow = self::pilot_flow();

		$flow->destination->body_format = 'text';
		$flow->payload                  = self::literal( 'Order received' );

		$plan = self::plan( $flow );
		self::assertSame( 'Order received', $plan->body );
		self::assertSame( BodySerializer::TEXT_TYPE, $plan->content_type );

		$flow->destination->headers = array(
			(object) array(
				'name'  => 'Content-Type',
				'value' => 'text/csv; charset=utf-8',
			),
			(object) array(
				'name'  => 'X-Source',
				'value' => 'wordpress',
			),
		);

		$plan = self::plan( $flow );
		self::assertSame( 'text/csv; charset=utf-8', $plan->content_type );
		self::assertSame( array( array( 'X-Source', 'wordpress' ) ), $plan->headers, 'The media type is not sent twice.' );

		$flow->payload = self::object( array( 'a' => 1 ) );
		self::assertSame( 'webhook_craft_text_body_not_string@/payload', self::failure( $flow ) );
	}

	public function test_get_and_none_send_no_body(): void {
		$flow = self::pilot_flow();

		$flow->destination->method      = 'GET';
		$flow->destination->body_format = 'none';

		$plan = self::plan( $flow );
		self::assertNull( $plan->body );
		self::assertNull( $plan->content_type );

		$flow->destination->method = 'DELETE';
		self::assertNull( self::plan( $flow )->body );
	}

	public function test_policy_violations_stop_planning(): void {
		$flow = self::pilot_flow();

		$flow->destination->url = 'https://127.0.0.1/hook';
		self::assertSame( 'webhook_craft_url_host_not_public@/destination/url', self::failure( $flow ) );

		$flow->destination->url     = 'https://example.com/hook';
		$flow->destination->headers = array(
			(object) array(
				'name'  => 'X-Api-Key',
				'value' => 'not-the-credential',
			),
		);
		self::assertSame( 'webhook_craft_header_reserved@/destination/headers/0/name', self::failure( $flow, array( 'X-Api-Key' ) ) );

		$flow->destination->headers = array();
		$flow->destination->url     = 'https://example.com/hook?order=1';
		$flow->destination->query   = array(
			(object) array(
				'key'   => 'order',
				'value' => self::literal( '2' ),
			),
		);
		self::assertSame( 'webhook_craft_query_key_ambiguous@/destination/query/0/key', self::failure( $flow ) );
	}

	public function test_the_idempotency_header_is_reserved(): void {
		$flow = self::pilot_flow();

		$flow->delivery->receiver_idempotency = (object) array( 'header' => 'Idempotency-Key' );
		$flow->destination->headers           = array(
			(object) array(
				'name'  => 'idempotency-key',
				'value' => 'fixed',
			),
		);

		self::assertSame( 'webhook_craft_header_reserved@/destination/headers/0/name', self::failure( $flow ) );
		self::assertSame( array( 'webhook_craft_header_reserved', '/destination/headers/0/name' ), RequestPlanner::policy_violation( self::definition( $flow ) ) );
	}

	public function test_the_idempotency_header_itself_follows_the_header_rules(): void {
		$flow = self::pilot_flow();

		$flow->destination->headers = array();
		foreach ( array( 'Authorization', 'host', 'Content-Type', 'X-Webhook-Craft-Delivery-Id', 'Transfer-Encoding' ) as $name ) {
			$flow->delivery->receiver_idempotency = (object) array( 'header' => $name );
			$expected                             = 'webhook_craft_header_reserved';

			self::assertSame( $expected . '@/delivery/receiver_idempotency/header', self::failure( $flow ), $name );
			self::assertSame( array( $expected, '/delivery/receiver_idempotency/header' ), RequestPlanner::policy_violation( self::definition( $flow ) ), $name );
		}

		$flow->delivery->receiver_idempotency = (object) array( 'header' => 'x-API-key' );
		self::assertSame( 'webhook_craft_header_reserved@/delivery/receiver_idempotency/header', self::failure( $flow, array( 'X-Api-Key' ) ), 'The credential header is taken.' );

		$flow->delivery->receiver_idempotency = (object) array( 'header' => 'Idempotency-Key' );
		self::assertNull( RequestPlanner::policy_violation( self::definition( $flow ), array( 'X-Api-Key' ) ) );
	}

	public function test_query_keys_that_collide_are_rejected_before_any_value_is_compiled(): void {
		$flow = self::pilot_flow();

		$flow->destination->query = array(
			(object) array(
				'key'   => 'source',
				'value' => self::literal( 'wp' ),
			),
		);

		foreach ( array( 'https://example.com/hook?source=one', 'https://example.com/hook?so%75rce=one', 'https://example.com/hook?v=1&source' ) as $url ) {
			$flow->destination->url = $url;
			self::assertSame( array( 'webhook_craft_query_key_ambiguous', '/destination/query/0/key' ), RequestPlanner::policy_violation( self::definition( $flow ) ), $url );
		}

		$flow->destination->url   = 'https://example.com/hook?v=1';
		$flow->destination->query = array(
			(object) array(
				'key'   => 'a',
				'value' => self::literal( '1' ),
			),
			(object) array(
				'key'   => 'a',
				'value' => self::literal( '2' ),
			),
		);
		self::assertSame( array( 'webhook_craft_query_key_ambiguous', '/destination/query/1/key' ), RequestPlanner::policy_violation( self::definition( $flow ) ) );
	}

	public function test_every_body_format_is_bounded_by_its_encoded_bytes(): void {
		$limit = FlowSchema::MAX_BODY_BYTES;

		$form = static fn ( string $value ): DataValue => DataValue::object_of( array( 'a' => DataValue::string( $value ) ) );
		self::assertSame( $limit, self::encoded_length( 'form', $form( str_repeat( 'x', $limit - 2 ) ) ) );
		self::assertSame( 'webhook_craft_body_too_large', self::encode_failure( 'form', $form( str_repeat( 'x', $limit - 1 ) ) ) );
		self::assertSame( 'webhook_craft_body_too_large', self::encode_failure( 'form', $form( str_repeat( ' ', 180000 ) ) ), 'Percent-encoding triples a space.' );
		self::assertSame(
			'webhook_craft_body_too_large',
			self::encode_failure(
				'form',
				DataValue::object_of(
					array(
						'a' => DataValue::string( str_repeat( 'x', $limit - 4 ) ),
						'b' => DataValue::string( '' ),
					)
				)
			),
			'The separator and the second pair count.'
		);

		self::assertSame( $limit, self::encoded_length( 'text', DataValue::string( str_repeat( 'x', $limit ) ) ) );
		self::assertSame( 'webhook_craft_body_too_large', self::encode_failure( 'text', DataValue::string( str_repeat( 'x', $limit + 1 ) ) ) );

		self::assertSame( $limit, self::encoded_length( 'json', DataValue::string( str_repeat( 'x', $limit - 2 ) ) ) );
		self::assertSame( 'webhook_craft_body_too_large', self::encode_failure( 'json', DataValue::string( str_repeat( 'x', $limit - 1 ) ) ) );
	}

	/**
	 * The byte length of an encoded body.
	 *
	 * @param string    $format  Body format.
	 * @param DataValue $payload Payload.
	 */
	private static function encoded_length( string $format, DataValue $payload ): int {
		$encoded = BodySerializer::encode( $format, $payload );
		self::assertNotNull( $encoded );

		return strlen( $encoded[0] );
	}

	/**
	 * The code of a failing body encoding.
	 *
	 * @param string    $format  Body format.
	 * @param DataValue $payload Payload.
	 */
	private static function encode_failure( string $format, DataValue $payload ): string {
		try {
			BodySerializer::encode( $format, $payload );
		} catch ( RequestPlanException $e ) {
			self::assertSame( '/payload', $e->pointer );

			return $e->getMessage();
		}

		self::fail( 'The body was encoded.' );
	}

	public function test_scalars_become_text_the_same_way_everywhere(): void {
		self::assertSame( 'true', BodySerializer::scalar_text( DataValue::boolean( true ) ) );
		self::assertSame( 'false', BodySerializer::scalar_text( DataValue::boolean( false ) ) );
		self::assertSame( '', BodySerializer::scalar_text( DataValue::null() ) );
		self::assertSame( '-12', BodySerializer::scalar_text( DataValue::integer( -12 ) ) );
		self::assertSame( '849.00', BodySerializer::scalar_text( DataValue::decimal( '849.00' ) ) );
		self::assertSame( '2026-12-16T06:00:00Z', BodySerializer::scalar_text( DataValue::datetime( '2026-12-16T06:00:00Z' ) ) );
		self::assertNull( BodySerializer::scalar_text( DataValue::missing() ) );
		self::assertNull( BodySerializer::scalar_text( DataValue::list_of( array() ) ) );
	}
}
