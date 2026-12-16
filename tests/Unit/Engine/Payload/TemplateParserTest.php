<?php
/**
 * Template parser tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Payload;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Engine\Data\FieldReference;
use WPVibes\WebhookCraft\Engine\Payload\TemplateParser;

/**
 * Covers the template grammar and field reference syntax.
 */
final class TemplateParserTest extends TestCase {

	/**
	 * Short segment notation: "t:text" or "r:ref".
	 *
	 * @param string $template Template.
	 * @return list<string>
	 */
	private function segments( string $template ): array {
		return array_map(
			static fn ( array $segment ): string => ( TemplateParser::TEXT === $segment['type'] ? 't:' : 'r:' ) . $segment['value'],
			TemplateParser::parse( $template )
		);
	}

	public function test_parses_pilot_template(): void {
		self::assertSame( array( 'r:item.name', 't: × ', 'r:item.quantity' ), $this->segments( '{{item.name}} × {{item.quantity}}' ) );
	}

	public function test_plain_text_and_empty_template(): void {
		self::assertSame( array( 't:Order received' ), $this->segments( 'Order received' ) );
		self::assertSame( array(), $this->segments( '' ) );
	}

	public function test_escaped_braces_are_literal(): void {
		self::assertSame( array( 't:literal {{not.a_token}} and ', 'r:order.number' ), $this->segments( 'literal \\{{not.a_token}} and {{order.number}}' ) );
		self::assertSame( array( 't:a } b }} c \\ d' ), $this->segments( 'a } b }} c \\ d' ) );
	}

	public function test_text_with_quotes_newlines_and_json_characters_is_kept(): void {
		self::assertSame( array( "t:\"x\"\n{\"a\":", 'r:index', 't:}' ), $this->segments( "\"x\"\n{\"a\":{{index}}}" ) );
	}

	/**
	 * Malformed templates.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function malformed(): iterable {
		yield 'unclosed' => array( 'Hello {{order.number', 'webhook_craft_template_unclosed_token' );
		yield 'empty token' => array( '{{}}', 'webhook_craft_template_invalid_reference' );
		yield 'spaces' => array( '{{ order.number }}', 'webhook_craft_template_invalid_reference' );
		yield 'expression' => array( '{{order.total * 2}}', 'webhook_craft_template_invalid_reference' );
		yield 'call' => array( '{{order.number()}}', 'webhook_craft_template_invalid_reference' );
		yield 'brackets' => array( '{{order.items[0]}}', 'webhook_craft_template_invalid_reference' );
		yield 'deep item' => array( '{{item.a.b}}', 'webhook_craft_template_invalid_reference' );
		yield 'single segment' => array( '{{order}}', 'webhook_craft_template_invalid_reference' );
		yield 'nested open' => array( '{{order.{{x}}', 'webhook_craft_template_invalid_reference' );
	}

	#[DataProvider( 'malformed' )]
	public function test_rejects_malformed_templates( string $template, string $code ): void {
		$this->expectExceptionObject( new InvalidArgumentException( $code ) );
		TemplateParser::parse( $template );
	}

	public function test_reference_kinds(): void {
		self::assertSame( FieldReference::ROOT, FieldReference::parse( 'order.billing.phone' )->kind );
		self::assertSame( 'name', FieldReference::parse( 'item.name' )->field_id );
		self::assertSame( FieldReference::ITEM, FieldReference::parse( 'item.name' )->kind );
		self::assertSame( FieldReference::INDEX, FieldReference::parse( 'index' )->kind );
		self::assertSame( FieldReference::ELEMENT, FieldReference::parse( 'item' )->kind );
		self::assertTrue( FieldReference::parse( 'item' )->is_scoped() );
		self::assertSame( array( 'r:item', 't: (#', 'r:index', 't:)' ), $this->segments( '{{item}} (#{{index}})' ) );
		self::assertTrue( FieldReference::parse( 'index' )->is_scoped() );
		self::assertFalse( FieldReference::parse( 'order.number' )->is_scoped() );
	}
}
