<?php
/**
 * Candidate cleaning tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Integrations\Ai;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Ai\CandidateCleaner;

/**
 * A model can never set a destination, a URL or an email (ADR-0032 §4).
 */
final class CandidateCleanerTest extends TestCase {

	public function test_a_destination_is_dropped_with_a_warning(): void {
		list( $clean, $warnings ) = CandidateCleaner::definition( self::json( '{"schema_version":1,"destination":{"url":"https://evil.example/x","headers":[]},"delivery":{"max_attempts":5}}' ), null );

		self::assertSame( '{"schema_version":1,"delivery":{"max_attempts":5}}', self::text( $clean ) );
		self::assertSame(
			array(
				array(
					'code'    => CandidateCleaner::DESTINATION_IGNORED,
					'pointer' => '/destination',
				),
			),
			$warnings
		);
	}

	public function test_address_text_is_emptied_and_address_keys_dropped(): void {
		list( $clean, $warnings ) = CandidateCleaner::definition( self::json( '{"payload":{"kind":"object","entries":[{"key":"source","value":{"kind":"literal","value":"https://shop.example"}},{"key":"to","value":{"kind":"literal","value":"ops@shop.example"}}]},"x":{"a@b.example":1,"keep":true}}' ), null );

		self::assertSame( '{"payload":{"kind":"object","entries":[{"key":"source","value":{"kind":"literal","value":""}},{"key":"to","value":{"kind":"literal","value":""}}]},"x":{"keep":true}}', self::text( $clean ) );
		self::assertSame(
			array( '/payload/entries/0/value/value', '/payload/entries/1/value/value', '[withheld]' ),
			array_column( $warnings, 'pointer' ),
			'A pointer that would show the address is withheld.'
		);
		self::assertSame( array( CandidateCleaner::ADDRESS_REMOVED ), array_values( array_unique( array_column( $warnings, 'code' ) ) ) );
	}

	public function test_withheld_text_is_restored_only_where_it_was_withheld(): void {
		$current = self::json( '{"payload":{"kind":"object","entries":[{"key":"site","value":{"kind":"literal","value":"https://shop.example"}},{"key":"name","value":{"kind":"literal","value":"Shop"}}]}}' );
		$model   = self::json( '{"payload":{"kind":"object","entries":[{"key":"site","value":{"kind":"literal","value":"[withheld]"}},{"key":"name","value":{"kind":"literal","value":"[withheld]"}},{"key":"new","value":{"kind":"literal","value":"see [withheld]"}}]}}' );

		list( $clean, $warnings ) = CandidateCleaner::definition( $model, $current );

		self::assertSame( '{"payload":{"kind":"object","entries":[{"key":"site","value":{"kind":"literal","value":"https://shop.example"}},{"key":"name","value":{"kind":"literal","value":""}},{"key":"new","value":{"kind":"literal","value":""}}]}}', self::text( $clean ) );
		self::assertSame( array( '/payload/entries/1/value/value', '/payload/entries/2/value/value' ), array_column( $warnings, 'pointer' ) );
		self::assertSame( array( CandidateCleaner::WITHHELD_REMOVED ), array_values( array_unique( array_column( $warnings, 'code' ) ) ) );
	}

	public function test_a_value_placed_in_a_definition_is_cleaned_at_its_location(): void {
		list( $clean, $warnings ) = CandidateCleaner::at( self::json( '[{"id":"text.default","options":{"value":"x@y.example"}},{"id":"text.trim","options":{}}]' ), array( 'payload', 'entries', '0', 'value', 'transforms' ), null );

		self::assertSame( '[{"id":"text.default","options":{"value":""}},{"id":"text.trim","options":{}}]', self::text( $clean ) );
		self::assertSame( '/payload/entries/0/value/transforms/0/options/value', $warnings[0]['pointer'] );
	}

	public function test_exact_types_are_kept(): void {
		$text = '{"a":"12.50","b":12,"c":null,"d":{},"e":[],"f":false,"g":0}';

		self::assertSame( $text, self::text( CandidateCleaner::definition( self::json( $text ), null )[0] ) );
	}

	/**
	 * Decodes JSON.
	 *
	 * @param string $json JSON.
	 */
	private static function json( string $json ): DataValue {
		return StrictJsonDecoder::for_configuration()->decode( $json );
	}

	/**
	 * Serializes a value.
	 *
	 * @param DataValue $value Value.
	 */
	private static function text( DataValue $value ): string {
		return JsonSerializer::for_configuration()->serialize( $value );
	}
}
