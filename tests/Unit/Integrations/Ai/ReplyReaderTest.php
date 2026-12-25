<?php
/**
 * Model reply reading tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Integrations\Ai;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Integrations\Ai\MalformedReply;
use WPVibes\WebhookCraft\Integrations\Ai\ReplyReader;

/**
 * A model reply is untrusted input: only the exact format is read (ADR-0032 §3).
 */
final class ReplyReaderTest extends TestCase {

	public function test_a_reply_in_the_format_is_read(): void {
		$read = ReplyReader::read( self::reply( '{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}}}', array( 'Posts only' ), array( 'Destination URL' ) ), ValueType::OBJECT );

		self::assertSame( ValueType::OBJECT, $read['candidate']->type() );
		self::assertSame( array( 'Posts only' ), $read['assumptions'] );
		self::assertSame( array( 'Destination URL' ), $read['unresolved'] );
	}

	public function test_a_reply_in_one_code_fence_is_read_without_it(): void {
		$read = ReplyReader::read( "```json\n" . self::reply( '[]' ) . "\n```", ValueType::LIST );

		self::assertSame( ValueType::LIST, $read['candidate']->type() );
	}

	public function test_a_reply_out_of_format_is_refused_with_a_fixed_reason(): void {
		$cases = array(
			'not json'             => array( 'Sure! Here is your flow.', ValueType::OBJECT ),
			'a list'               => array( '[1,2]', ValueType::OBJECT ),
			'a missing member'     => array( '{"candidate_json":"{}","assumptions":[]}', ValueType::OBJECT ),
			'an extra member'      => array( '{"candidate_json":"{}","assumptions":[],"unresolved":[],"publish":true}', ValueType::OBJECT ),
			'a candidate object'   => array( '{"candidate_json":{},"assumptions":[],"unresolved":[]}', ValueType::OBJECT ),
			'candidate not json'   => array( self::reply( '{"a":' ), ValueType::OBJECT ),
			'duplicate keys'       => array( self::reply( '{"a":1,"a":2}' ), ValueType::OBJECT ),
			'the wrong container'  => array( self::reply( '{}' ), ValueType::LIST ),
			'notes not strings'    => array( '{"candidate_json":"{}","assumptions":[1],"unresolved":[]}', ValueType::OBJECT ),
			'notes not a list'     => array( '{"candidate_json":"{}","assumptions":"none","unresolved":[]}', ValueType::OBJECT ),
			'too deep a candidate' => array( self::reply( str_repeat( '[', 200 ) . str_repeat( ']', 200 ) ), ValueType::LIST ),
		);

		foreach ( $cases as $name => list( $text, $container ) ) {
			try {
				ReplyReader::read( $text, $container );
				self::fail( $name . ' was read.' );
			} catch ( MalformedReply $e ) {
				self::assertStringNotContainsString( 'Sure!', $e->getMessage(), $name );
				self::assertNotSame( '', $e->getMessage(), $name );
			}
		}
	}

	public function test_notes_are_bounded_and_never_hold_an_address(): void {
		$many = array();
		for ( $i = 0; $i < 15; $i++ ) {
			$many[] = 'Note ' . $i;
		}
		$read = ReplyReader::read( self::reply( '{}', array_merge( array( '  ', str_repeat( 'é', 400 ) ), $many ), array( 'Send to https://crm.example.com/hook', 'Ask jane@example.com' ) ), ValueType::OBJECT );

		self::assertCount( ReplyReader::MAX_NOTES, $read['assumptions'] );
		self::assertSame( ReplyReader::MAX_NOTE_CHARS, mb_strlen( $read['assumptions'][0], 'UTF-8' ), 'A long note is cut, by characters.' );
		self::assertSame( 'Note 0', $read['assumptions'][1], 'An empty note is dropped.' );
		self::assertSame( array( '[withheld]', '[withheld]' ), $read['unresolved'] );
	}

	public function test_the_schema_requires_exactly_the_three_members(): void {
		$schema = ReplyReader::schema();

		self::assertFalse( $schema['additionalProperties'] );
		self::assertSame( array( 'candidate_json', 'assumptions', 'unresolved' ), $schema['required'] );
	}

	/**
	 * A reply in the format.
	 *
	 * @param string   $candidate   Candidate JSON.
	 * @param string[] $assumptions Assumptions.
	 * @param string[] $unresolved  Unresolved notes.
	 */
	private static function reply( string $candidate, array $assumptions = array(), array $unresolved = array() ): string {
		return (string) json_encode(
			array(
				'candidate_json' => $candidate,
				'assumptions'    => $assumptions,
				'unresolved'     => $unresolved,
			),
			JSON_UNESCAPED_UNICODE
		);
	}
}
