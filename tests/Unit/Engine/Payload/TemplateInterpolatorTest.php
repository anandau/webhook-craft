<?php
/**
 * Template interpolation tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Payload;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Payload\TemplateInterpolator;

/**
 * Covers scalar-only interpolation, missing references, escapes and bounds.
 */
final class TemplateInterpolatorTest extends TestCase {

	/**
	 * References resolved so far.
	 *
	 * @var list<string>
	 */
	private array $resolved = array();

	/**
	 * Renders with fixed values.
	 *
	 * @param string                   $template Template.
	 * @param array<string, DataValue> $values   Values by reference; absent ones are missing.
	 */
	private function render( string $template, array $values ): DataValue {
		$this->resolved = array();

		return TemplateInterpolator::render(
			$template,
			function ( string $reference ) use ( $values ): DataValue {
				$this->resolved[] = $reference;

				return $values[ $reference ] ?? DataValue::missing();
			},
			Path::root()->with( 'payload' )->with( 'template' )
		);
	}

	/**
	 * The `code@pointer` of a failing render.
	 *
	 * @param string                   $template Template.
	 * @param array<string, DataValue> $values   Values.
	 */
	private function failure( string $template, array $values ): string {
		try {
			$this->render( $template, $values );
		} catch ( EvaluationException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( 'The template did not fail.' );
	}

	public function test_scalars_are_written_as_text(): void {
		$values = array(
			'item.name'     => DataValue::string( 'Ker Sangri' ),
			'item.quantity' => DataValue::integer( 2 ),
			'order.total'   => DataValue::decimal( '849.00' ),
			'order.paid'    => DataValue::boolean( false ),
			'order.date'    => DataValue::datetime( '2026-12-16T11:30:00+05:30' ),
		);

		self::assertSame( 'Ker Sangri × 2', $this->render( '{{item.name}} × {{item.quantity}}', $values )->raw() );
		self::assertSame( '849.00|false|2026-12-16T11:30:00+05:30', $this->render( '{{order.total}}|{{order.paid}}|{{order.date}}', $values )->raw() );
		self::assertSame( 'plain', $this->render( 'plain', array() )->raw() );
		self::assertSame( '', $this->render( '', array() )->raw() );
	}

	public function test_values_are_never_parsed_again(): void {
		$values = array(
			'order.a' => DataValue::string( '{{order.b}} "quoted"' . "\n" . '\\{{order.b}}' ),
			'order.b' => DataValue::string( 'never' ),
		);

		self::assertSame( '{{order.b}} "quoted"' . "\n" . '\\{{order.b}}!', $this->render( '{{order.a}}!', $values )->raw() );
		self::assertSame( array( 'order.a' ), $this->resolved );
	}

	public function test_escaped_braces_are_literal(): void {
		self::assertSame( 'Use {{order.number}} for x', $this->render( 'Use \\{{order.number}} for {{order.a}}', array( 'order.a' => DataValue::string( 'x' ) ) )->raw() );
	}

	public function test_a_missing_reference_makes_the_template_missing(): void {
		$result = $this->render( 'Hi {{order.name}}, order {{order.number}}', array( 'order.number' => DataValue::string( '1042' ) ) );

		self::assertTrue( $result->is_missing(), 'No unresolved token text.' );
		self::assertSame( array( 'order.name' ), $this->resolved, 'Later tokens are not resolved.' );
	}

	public function test_non_scalars_and_null_are_errors(): void {
		self::assertSame( 'webhook_craft_template_reference_null@/payload/template', $this->failure( 'x {{order.a}}', array( 'order.a' => DataValue::null() ) ) );
		self::assertSame( 'webhook_craft_template_reference_not_scalar@/payload/template', $this->failure( 'x {{order.a}}', array( 'order.a' => DataValue::list_of( array() ) ) ) );
		self::assertSame( 'webhook_craft_template_reference_not_scalar@/payload/template', $this->failure( 'x {{order.a}}', array( 'order.a' => DataValue::object_of( array() ) ) ) );
		self::assertSame( 'webhook_craft_template_reference_not_scalar@/payload/template', $this->failure( 'x {{order.a}}', array( 'order.a' => DataValue::json_number( '1.5' ) ) ) );
	}

	public function test_malformed_and_oversized_templates_are_errors(): void {
		self::assertSame( 'webhook_craft_template_unclosed_token@/payload/template', $this->failure( 'x {{a', array() ) );
		self::assertSame( 'webhook_craft_template_too_long@/payload/template', $this->failure( str_repeat( 'x', 4097 ), array() ) );
		self::assertSame( str_repeat( 'x', 4096 ), $this->render( str_repeat( 'x', 4096 ), array() )->raw(), 'The limit itself is allowed.' );

		$big = array( 'order.a' => DataValue::string( str_repeat( 'y', 300000 ) ) );
		self::assertSame( 'webhook_craft_value_too_large@/payload/template', $this->failure( '{{order.a}}{{order.a}}', $big ) );
	}

	public function test_the_body_limit_covers_literal_text_and_every_value(): void {
		$limit = FlowSchema::MAX_BODY_BYTES;
		$exact = array( 'order.a' => DataValue::string( str_repeat( 'y', $limit ) ) );
		$short = array( 'order.a' => DataValue::string( str_repeat( 'y', $limit - 1 ) ) );
		$over  = array( 'order.a' => DataValue::string( str_repeat( 'y', $limit + 1 ) ) );

		self::assertSame( str_repeat( 'y', $limit ), $this->render( '{{order.a}}', $exact )->raw(), 'The limit itself is allowed.' );
		self::assertSame( str_repeat( 'y', $limit - 1 ) . '!', $this->render( '{{order.a}}!', $short )->raw() );
		self::assertSame( 'webhook_craft_value_too_large@/payload/template', $this->failure( '{{order.a}}!', $exact ), 'A trailing literal cannot pass the limit.' );
		self::assertSame( 'webhook_craft_value_too_large@/payload/template', $this->failure( '{{order.a}}', $over ) );
	}

	public function test_resolved_text_must_be_valid_utf8(): void {
		self::assertSame( 'webhook_craft_invalid_utf8@/payload/template', $this->failure( 'x {{order.a}}', array( 'order.a' => DataValue::string( "Jodhpur\xFF" ) ) ) );
	}
}
