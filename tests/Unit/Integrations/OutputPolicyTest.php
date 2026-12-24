<?php
/**
 * Agent output policy tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Integrations;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;

/**
 * What an agent answer may hold: no URL and no email address, however it is written (ADR-0029).
 */
final class OutputPolicyTest extends TestCase {

	public function test_urls_and_emails_are_found_however_they_are_written(): void {
		foreach (
			array(
				'https://shop.test/',
				'{"value":"https:\/\/shop.test\/"}',
				'ftp://files.test',
				'//cdn.shop.test/a.png',
				'see www.shop.test',
				'jane@shop.test',
				'{"value":"jane\u0040shop.test"}',
				'/destination/https:~1~1shop.test~1private',
			) as $text
		) {
			self::assertTrue( OutputPolicy::exposes( $text ), $text );
		}
	}

	public function test_ordinary_values_and_pointers_are_kept(): void {
		foreach ( array( 'Example Site', '/payload/entries/0/value', 'text.trim', 'webhook_craft_invalid_type', '12.50', '2026-12-22T10:15:20Z', 'a / b', '@handle' ) as $text ) {
			self::assertFalse( OutputPolicy::exposes( $text ), $text );
		}
	}

	public function test_issue_pointers_withhold_each_segment_that_exposes_something(): void {
		self::assertSame(
			array(
				array(
					'code'    => 'webhook_craft_unknown_member',
					'pointer' => '/destination/' . OutputPolicy::WITHHELD,
				),
				array(
					'code'    => 'webhook_craft_unknown_member',
					'pointer' => '/payload/' . OutputPolicy::WITHHELD . '/value',
					'offset'  => 4,
				),
				array(
					'code'    => 'webhook_craft_invalid_type',
					'pointer' => '/payload/entries/0/a~1b',
				),
				array(
					'code'    => 'webhook_craft_definition_unreadable',
					'pointer' => '',
				),
			),
			OutputPolicy::issues(
				array(
					array(
						'code'    => 'webhook_craft_unknown_member',
						'pointer' => '/destination/https:~1~1receiver.shop.test~1private-path',
					),
					array(
						'code'    => 'webhook_craft_unknown_member',
						'pointer' => '/payload/jane@shop.test/value',
						'offset'  => 4,
					),
					array(
						'code'    => 'webhook_craft_invalid_type',
						'pointer' => '/payload/entries/0/a~1b',
					),
					array(
						'code'    => 'webhook_craft_definition_unreadable',
						'pointer' => '',
					),
				)
			),
			'A URL or email segment is withheld; the rest of the location, escapes included, stays.'
		);
	}

	public function test_scrub_replaces_only_the_strings_that_expose_something(): void {
		self::assertSame(
			array(
				array(
					'pointer'    => '/payload/entries/0/value',
					'step'       => 'field',
					'attributes' => array(
						'ref'                  => 'site.url',
						'value'                => OutputPolicy::WITHHELD,
						OutputPolicy::WITHHELD => 1,
						'count'                => 3,
						'flag'                 => null,
					),
				),
			),
			OutputPolicy::scrub(
				array(
					array(
						'pointer'    => '/payload/entries/0/value',
						'step'       => 'field',
						'attributes' => array(
							'ref'            => 'site.url',
							'value'          => 'https://shop.test/',
							'jane@shop.test' => 1,
							'count'          => 3,
							'flag'           => null,
						),
					),
				)
			)
		);
	}
}
