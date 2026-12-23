<?php
/**
 * Tests of the transformers added in checkpoint 4A.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Transform;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Polyfill\Mbstring\Mbstring;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Number\CurrencyMinorUnits;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\PhoneNormalize;
use WPVibes\WebhookCraft\Engine\Transform\TransformPipeline;
use WPVibes\WebhookCraft\Tests\Support\CoreCatalog;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Covers the rest of the ARCHITECTURE.md §8 catalog (docs/PHASE_4_PLAN.md, checkpoint 4A)
 * against the §17.1 cases: international and national phone numbers, exact arithmetic and
 * rounding, zero- and three-decimal currencies, timezones and daylight saving, empty lists,
 * stable unique and sum.
 */
final class CatalogTransformersTest extends TestCase {

	/**
	 * Runs one step in the site timezone `$zone` and returns the result.
	 *
	 * @param string    $id      Transformer ID.
	 * @param DataValue $input   Input.
	 * @param string    $options Options JSON.
	 * @param string    $zone    Site timezone.
	 */
	private static function run_transform( string $id, DataValue $input, string $options = '{}', string $zone = 'UTC' ): DataValue {
		$steps   = StrictJsonDecoder::for_configuration()->decode( '[{"id":' . json_encode( $id ) . ',"options":' . $options . '}]' );
		$context = EvaluationContext::create( new FixedClock(), 'en_US', new DateTimeZone( $zone ) );

		return ( new TransformPipeline( CoreCatalog::create() ) )->apply( $input, $steps, Path::root()->with( 'transforms' ), $context );
	}

	/**
	 * The `code@pointer` of an expected failure.
	 *
	 * @param string    $id      Transformer ID.
	 * @param DataValue $input   Input.
	 * @param string    $options Options JSON.
	 */
	private static function failure( string $id, DataValue $input, string $options = '{}' ): string {
		try {
			self::run_transform( $id, $input, $options );
		} catch ( EvaluationException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( $id . ' did not fail.' );
	}

	/**
	 * The raw result of one step.
	 *
	 * @param string    $id      Transformer ID.
	 * @param DataValue $input   Input.
	 * @param string    $options Options JSON.
	 * @param string    $zone    Site timezone.
	 */
	private static function raw( string $id, DataValue $input, string $options = '{}', string $zone = 'UTC' ): mixed {
		return self::run_transform( $id, $input, $options, $zone )->raw();
	}

	/**
	 * The JSON of a result.
	 *
	 * @param DataValue $value Value.
	 */
	private static function json( DataValue $value ): string {
		return JsonSerializer::for_payloads()->serialize( $value );
	}

	/**
	 * A list of strings.
	 *
	 * @param string ...$items Items.
	 */
	private static function strings( string ...$items ): DataValue {
		return DataValue::list_of( array_map( array( DataValue::class, 'string' ), $items ) );
	}

	public function test_text_title(): void {
		self::assertSame( 'Ramesh Sharma', self::raw( 'text.title', DataValue::string( 'ramesh SHARMA' ) ) );
		self::assertSame( "O'neil Mcdonald-Smith", self::raw( 'text.title', DataValue::string( "o'NEIL mcdonald-smith" ) ), 'Apostrophes stay inside a word; hyphens start one.' );
		self::assertSame( 'Élan 3rd Floor', self::raw( 'text.title', DataValue::string( 'éLAN 3RD floor' ) ), 'Unicode letters; a word may start with a digit.' );
		self::assertSame( 'मारवाड़ी Store', self::raw( 'text.title', DataValue::string( 'मारवाड़ी STORE' ) ), 'Caseless scripts are unchanged.' );
		self::assertSame( '', self::raw( 'text.title', DataValue::string( '' ) ) );
		self::assertSame( 'webhook_craft_invalid_utf8@/transforms/0', self::failure( 'text.title', DataValue::string( "\xC3" ) ) );
	}

	public function test_text_strip_html(): void {
		self::assertSame( 'Fish & chips', self::raw( 'text.strip_html', DataValue::string( '<p>Fish &amp; chips</p>' ) ) );
		self::assertSame( 'ac', self::raw( 'text.strip_html', DataValue::string( '<b>a</b><script type="x">alert("<b>")</script><!-- note -->c<style>p{}</style>' ) ), 'Scripts, styles and comments go with their content.' );
		self::assertSame( 'Fish &amp; chips', self::raw( 'text.strip_html', DataValue::string( '<i>Fish &amp; chips</i>' ), '{"decode_entities":false}' ) );
		self::assertSame( '<b> is text', self::raw( 'text.strip_html', DataValue::string( '&lt;b&gt; is text' ) ), 'Decoded once, never stripped again.' );
		self::assertSame( "line\n  two", self::raw( 'text.strip_html', DataValue::string( "line<br>\n  two" ) ), 'Whitespace is kept.' );
		self::assertSame( 'a < b and c > d', self::raw( 'text.strip_html', DataValue::string( 'a < b and <em>c</em> > d' ) ), 'A lone < is text.' );
		self::assertSame( 'link', self::raw( 'text.strip_html', DataValue::string( '<a href="x>y" title=\'a>b\'>link</a>' ) ), '> inside quoted attributes.' );
		self::assertSame( 'x', self::raw( 'text.strip_html', DataValue::string( '<!DOCTYPE html><?xml version="1.0"?>x' ) ) );
		self::assertSame( 'kept', self::raw( 'text.strip_html', DataValue::string( '<SCRIPT>gone</SCRIPT>kept<script>unclosed' ) ), 'Case-insensitive; an unclosed script runs to the end.' );
		self::assertSame( 'Keep thisAfter', self::raw( 'text.strip_html', DataValue::string( '<script-widget>Keep this</script-widget><p>After</p>' ) ), 'A custom element named script-… is an ordinary tag (F1).' );
		self::assertSame( 'Guide: ok', self::raw( 'text.strip_html', DataValue::string( '<style-guide data-x="1">Guide: </style-guide><b>ok</b>' ) ), 'Likewise style-….' );
		self::assertSame( 'ab', self::raw( 'text.strip_html', DataValue::string( 'a<script type="t" data-x="a>b"></script-x>gone</script >b' ) ), 'A real script ends only at its own end tag; > inside its quoted attributes.' );
		self::assertSame( 'ab', self::raw( 'text.strip_html', DataValue::string( 'a<style/>gone</style/>b' ) ) );
		self::assertSame( 'webhook_craft_invalid_utf8@/transforms/0', self::failure( 'text.strip_html', DataValue::string( "<p>\xFF</p>" ) ) );
	}

	public function test_text_split(): void {
		self::assertSame( '["red"," green","","blue"]', self::json( self::run_transform( 'text.split', DataValue::string( 'red, green,,blue' ), '{"delimiter":","}' ) ) );
		self::assertSame( '["red","green","blue"]', self::json( self::run_transform( 'text.split', DataValue::string( "red,\u{00A0}green, ,blue" ), '{"delimiter":",","trim":true,"remove_empty":true}' ) ) );
		self::assertSame( '[""]', self::json( self::run_transform( 'text.split', DataValue::string( '' ), '{"delimiter":","}' ) ) );
		self::assertSame( '[]', self::json( self::run_transform( 'text.split', DataValue::string( '' ), '{"delimiter":",","remove_empty":true}' ) ), 'An empty list, not missing.' );
		self::assertSame( '["a","b"]', self::json( self::run_transform( 'text.split', DataValue::string( 'a — b' ), '{"delimiter":" — "}' ) ), 'Multi-byte delimiters.' );

		$at_limit = str_repeat( 'x,', FlowSchema::MAX_LIST_ELEMENTS - 1 ) . 'x';
		self::assertCount( FlowSchema::MAX_LIST_ELEMENTS, self::run_transform( 'text.split', DataValue::string( $at_limit ), '{"delimiter":","}' )->list_items() );
		self::assertSame( 'webhook_craft_list_too_large@/transforms/0', self::failure( 'text.split', DataValue::string( $at_limit . ',x' ), '{"delimiter":","}' ), 'Never a shortened list.' );
		self::assertSame( 'webhook_craft_option_required@/transforms/0/options', self::failure( 'text.split', DataValue::string( 'a' ) ) );
	}

	public function test_url_encode(): void {
		self::assertSame( 'a%20b%26c%2Fd%3F%C3%BC', self::raw( 'url.encode', DataValue::string( 'a b&c/d?ü' ) ) );
		self::assertSame( 'AZaz09-._~', self::raw( 'url.encode', DataValue::string( 'AZaz09-._~' ) ), 'Unreserved characters stay.' );
		self::assertSame( 'webhook_craft_invalid_utf8@/transforms/0', self::failure( 'url.encode', DataValue::string( "\xC3" ) ) );
	}

	public function test_json_stringify(): void {
		$value = DataValue::object_of(
			array(
				'total' => DataValue::decimal( '849.00' ),
				'qty'   => DataValue::integer( 2 ),
				'none'  => DataValue::null(),
				'empty' => DataValue::object_of( array() ),
				'list'  => DataValue::list_of( array() ),
				'ok'    => DataValue::boolean( false ),
			)
		);

		self::assertSame( '{"total":"849.00","qty":2,"none":null,"empty":{},"list":[],"ok":false}', self::raw( 'json.stringify', $value ), 'Exactly as the payload writes it.' );
		self::assertSame( 'null', self::raw( 'json.stringify', DataValue::null() ) );
		self::assertSame( '"a\"b"', self::raw( 'json.stringify', DataValue::string( 'a"b' ) ) );
	}

	public function test_number_multiply_and_divide_are_exact(): void {
		self::assertSame( '152.82', self::raw( 'number.multiply', DataValue::decimal( '849.00' ), '{"factor":"0.18","scale":2}' ) );
		self::assertSame( '0.3', self::raw( 'number.multiply', DataValue::decimal( '0.1' ), '{"factor":"3","scale":1}' ), 'No binary floating point.' );
		self::assertSame( '-4.5', self::raw( 'number.multiply', DataValue::integer( -3 ), '{"factor":"1.5","scale":1}' ) );
		self::assertSame( '0.00', self::raw( 'number.multiply', DataValue::decimal( '-0.001' ), '{"factor":"1","scale":2}' ), 'Never negative zero.' );
		self::assertSame( '1.24', self::raw( 'number.multiply', DataValue::decimal( '1.235' ), '{"factor":"1","scale":2}' ), 'half_up by default.' );
		self::assertSame( '1.23', self::raw( 'number.multiply', DataValue::decimal( '1.235' ), '{"factor":"1","scale":2,"mode":"down"}' ) );

		self::assertSame( '3.33', self::raw( 'number.divide', DataValue::integer( 10 ), '{"divisor":"3","scale":2}' ) );
		self::assertSame( '0.67', self::raw( 'number.divide', DataValue::integer( 2 ), '{"divisor":"3","scale":2}' ) );
		self::assertSame( '-0.33', self::raw( 'number.divide', DataValue::integer( -1 ), '{"divisor":"3","scale":2}' ) );
		self::assertSame( '0.12', self::raw( 'number.divide', DataValue::decimal( '0.125' ), '{"divisor":"1","scale":2,"mode":"half_even"}' ) );
		self::assertSame( '0.13', self::raw( 'number.divide', DataValue::decimal( '0.125' ), '{"divisor":"1","scale":2}' ) );
		self::assertSame( '0.34', self::raw( 'number.divide', DataValue::integer( 1 ), '{"divisor":"3","scale":2,"mode":"up"}' ) );
		self::assertSame( '84900', self::raw( 'number.divide', DataValue::decimal( '849.00' ), '{"divisor":"0.01","scale":0}' ) );
		self::assertSame( '0.0000000001', self::raw( 'number.divide', DataValue::integer( 1 ), '{"divisor":"10000000000","scale":10}' ) );

		self::assertSame( 'webhook_craft_division_by_zero@/transforms/0/options', self::failure( 'number.divide', DataValue::integer( 1 ), '{"divisor":"0.00","scale":2}' ) );
		self::assertSame( 'webhook_craft_invalid_transform_options@/transforms/0/options', self::failure( 'number.multiply', DataValue::integer( 1 ), '{"factor":"1e3","scale":0}' ), 'Factors are canonical decimals.' );
		self::assertSame( 'webhook_craft_invalid_transform_options@/transforms/0/options', self::failure( 'number.multiply', DataValue::integer( 1 ), '{"factor":"-0","scale":0}' ) );
		self::assertSame( 'webhook_craft_number_overflow@/transforms/0', self::failure( 'number.multiply', DataValue::decimal( str_repeat( '9', 61 ) ), '{"factor":"2","scale":0}' ) );
	}

	public function test_number_minor_units_is_exact(): void {
		self::assertSame( 84900, self::raw( 'number.minor_units', DataValue::decimal( '849.00' ), '{"currency":"INR"}' ) );
		self::assertSame( 84910, self::raw( 'number.minor_units', DataValue::decimal( '849.1' ), '{"currency":"INR"}' ) );
		self::assertSame( 500, self::raw( 'number.minor_units', DataValue::integer( 500 ), '{"currency":"JPY"}' ), 'JPY has no minor unit.' );
		self::assertSame( 1234, self::raw( 'number.minor_units', DataValue::decimal( '1.234' ), '{"currency":"BHD"}' ), 'BHD has three.' );
		self::assertSame( -50, self::raw( 'number.minor_units', DataValue::decimal( '-0.50' ), '{"scale":2}' ) );
		self::assertSame( 0, self::raw( 'number.minor_units', DataValue::decimal( '0.00' ), '{"currency":"USD"}' ) );
		self::assertSame( 12, self::raw( 'number.minor_units', DataValue::decimal( '1.200' ), '{"scale":1}' ), 'Trailing zeros are exact.' );

		self::assertSame( 'webhook_craft_inexact_amount@/transforms/0', self::failure( 'number.minor_units', DataValue::decimal( '0.5' ), '{"currency":"JPY"}' ), 'Never rounded silently.' );
		self::assertSame( 'webhook_craft_inexact_amount@/transforms/0', self::failure( 'number.minor_units', DataValue::decimal( '849.005' ), '{"currency":"INR"}' ) );
		self::assertSame( 'webhook_craft_number_overflow@/transforms/0', self::failure( 'number.minor_units', DataValue::decimal( '99999999999999999999' ), '{"currency":"INR"}' ) );
		self::assertSame( 'webhook_craft_unknown_currency@/transforms/0/options', self::failure( 'number.minor_units', DataValue::integer( 1 ), '{"currency":"ABC"}' ) );
		self::assertSame( 'webhook_craft_unknown_currency@/transforms/0/options', self::failure( 'number.minor_units', DataValue::integer( 1 ), '{"currency":"XAU"}' ), 'Gold has no minor units.' );
		self::assertSame( 'webhook_craft_invalid_transform_options@/transforms/0/options', self::failure( 'number.minor_units', DataValue::integer( 1 ), '{"currency":"INR","scale":2}' ), 'Exactly one of currency and scale.' );
		self::assertSame( 'webhook_craft_invalid_transform_options@/transforms/0/options', self::failure( 'number.minor_units', DataValue::integer( 1 ) ) );
	}

	public function test_the_currency_table_is_iso_4217(): void {
		self::assertSame( 2, CurrencyMinorUnits::UNITS['INR'] );
		self::assertSame( 0, CurrencyMinorUnits::UNITS['JPY'] );
		self::assertSame( 3, CurrencyMinorUnits::UNITS['BHD'] );
		self::assertSame( 3, CurrencyMinorUnits::UNITS['IQD'], 'ISO 4217, not CLDR display digits.' );
		self::assertSame( 4, CurrencyMinorUnits::UNITS['CLF'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}\z/', CurrencyMinorUnits::PUBLISHED );
		foreach ( CurrencyMinorUnits::UNITS as $code => $digits ) {
			self::assertMatchesRegularExpression( '/^[A-Z]{3}\z/', $code );
			self::assertContains( $digits, array( 0, 2, 3, 4 ), $code );
		}
	}

	public function test_number_format(): void {
		self::assertSame( '12,34,567.50', self::raw( 'number.format', DataValue::decimal( '1234567.5' ), '{"decimals":2,"thousands_separator":",","grouping":"indian"}' ) );
		self::assertSame( '1,234,567.50', self::raw( 'number.format', DataValue::decimal( '1234567.5' ), '{"decimals":2,"thousands_separator":","}' ) );
		self::assertSame( '1.234.567,50', self::raw( 'number.format', DataValue::decimal( '1234567.5' ), '{"decimals":2,"decimal_separator":",","thousands_separator":"."}' ) );
		self::assertSame( '1234567', self::raw( 'number.format', DataValue::integer( 1234567 ), '{"decimals":0}' ), 'No separator by default.' );
		self::assertSame( '999', self::raw( 'number.format', DataValue::integer( 999 ), '{"decimals":0,"thousands_separator":",","grouping":"indian"}' ) );
		self::assertSame( '1,000', self::raw( 'number.format', DataValue::integer( 1000 ), '{"decimals":0,"thousands_separator":",","grouping":"indian"}' ) );
		self::assertSame( '-1,00,000.0', self::raw( 'number.format', DataValue::decimal( '-99999.96' ), '{"decimals":1,"thousands_separator":",","grouping":"indian"}' ), 'Rounding carries into a new group.' );
		self::assertSame( '0.00', self::raw( 'number.format', DataValue::decimal( '-0.004' ), '{"decimals":2}' ), 'Never negative zero.' );
	}

	public function test_currency_format(): void {
		self::assertSame( '₹849.00', self::raw( 'currency.format', DataValue::decimal( '849' ), '{"currency":"INR","symbol":"₹"}' ) );
		self::assertSame( '₹12,34,567.50', self::raw( 'currency.format', DataValue::decimal( '1234567.5' ), '{"currency":"INR","symbol":"₹","thousands_separator":",","grouping":"indian"}' ) );
		self::assertSame( '¥1,235', self::raw( 'currency.format', DataValue::decimal( '1234.5' ), '{"currency":"JPY","symbol":"¥","thousands_separator":","}' ), 'JPY: no decimals.' );
		self::assertSame( '1.235 BD', self::raw( 'currency.format', DataValue::decimal( '1.2345' ), '{"currency":"BHD","symbol":"BD","position":"after","space":true}' ), 'BHD: three decimals.' );
		self::assertSame( '-$5.00', self::raw( 'currency.format', DataValue::integer( -5 ), '{"currency":"USD","symbol":"$"}' ) );
		self::assertSame( 'webhook_craft_unknown_currency@/transforms/0/options', self::failure( 'currency.format', DataValue::integer( 1 ), '{"currency":"XYZ","symbol":"X"}' ) );
		self::assertSame( 'webhook_craft_option_required@/transforms/0/options', self::failure( 'currency.format', DataValue::integer( 1 ), '{"currency":"INR"}' ) );
	}

	public function test_date_format(): void {
		$moment = DataValue::datetime( '2026-12-16T06:00:00Z' );

		self::assertSame( '16 Dec 2026, 11:30', self::raw( 'date.format', $moment, '{"format":"d M Y, H:i","timezone":"Asia/Kolkata"}' ) );
		self::assertSame( '16 Dec 2026, 11:30', self::raw( 'date.format', $moment, '{"format":"d M Y, H:i"}', 'Asia/Kolkata' ), 'The site timezone by default.' );
		self::assertSame( '2026-12-16 06:00:00 +00:00', self::raw( 'date.format', DataValue::datetime( '2026-12-16T11:30:00+05:30' ), '{"format":"Y-m-d H:i:s P","timezone":"UTC"}' ) );
		self::assertSame( '06:00:00.123456', self::raw( 'date.format', DataValue::datetime( '2026-12-16T06:00:00.123456789Z' ), '{"format":"H:i:s.u","timezone":"UTC"}' ) );
		self::assertSame( 'Wednesday', self::raw( 'date.format', $moment, '{"format":"l","timezone":"Asia/Kolkata"}' ), 'English names.' );
		self::assertSame( 'webhook_craft_invalid_timezone@/transforms/0/options', self::failure( 'date.format', $moment, '{"format":"Y","timezone":"IST"}' ), 'Abbreviations are ambiguous.' );
		self::assertSame( 'webhook_craft_invalid_timezone@/transforms/0/options', self::failure( 'date.format', $moment, '{"format":"Y","timezone":"+05:30"}' ) );
		self::assertSame( 'webhook_craft_transform_type_mismatch@/transforms/0', self::failure( 'date.format', DataValue::string( '2026-12-16' ), '{"format":"Y"}' ) );
	}

	public function test_date_timestamp_is_in_seconds(): void {
		self::assertSame( 1797400800, self::raw( 'date.timestamp', DataValue::datetime( '2026-12-16T06:00:00Z' ) ) );
		self::assertSame( 1797400800, self::raw( 'date.timestamp', DataValue::datetime( '2026-12-16T11:30:00+05:30' ) ) );
		self::assertSame( 1797400800, self::raw( 'date.timestamp', DataValue::datetime( '2026-12-16T06:00:00.999Z' ) ), 'Fractions are dropped.' );
		self::assertSame( -1, self::raw( 'date.timestamp', DataValue::datetime( '1969-12-31T23:59:59.5Z' ) ), 'Toward the earlier second.' );
	}

	public function test_date_add_across_months_and_daylight_saving(): void {
		self::assertSame( '2026-02-28T10:00:00+05:30', self::raw( 'date.add', DataValue::datetime( '2026-01-31T10:00:00+05:30' ), '{"amount":1,"unit":"months","timezone":"Asia/Kolkata"}' ), 'The month\'s last day.' );
		self::assertSame( '2028-02-29T10:00:00+05:30', self::raw( 'date.add', DataValue::datetime( '2028-01-31T10:00:00+05:30' ), '{"amount":1,"unit":"months","timezone":"Asia/Kolkata"}' ), 'Leap year.' );
		self::assertSame( '2027-02-28T10:00:00+05:30', self::raw( 'date.add', DataValue::datetime( '2028-02-29T10:00:00+05:30' ), '{"amount":-1,"unit":"years","timezone":"Asia/Kolkata"}' ) );
		self::assertSame( '2025-11-30T10:00:00+05:30', self::raw( 'date.add', DataValue::datetime( '2026-01-31T10:00:00+05:30' ), '{"amount":-2,"unit":"months","timezone":"Asia/Kolkata"}' ) );

		// US daylight saving starts on 8 March 2026: a calendar day keeps the wall-clock time,
		// 24 hours does not.
		$before = DataValue::datetime( '2026-03-07T12:00:00-05:00' );
		self::assertSame( '2026-03-08T12:00:00-04:00', self::raw( 'date.add', $before, '{"amount":1,"unit":"days","timezone":"America/New_York"}' ) );
		self::assertSame( '2026-03-08T13:00:00-04:00', self::raw( 'date.add', $before, '{"amount":24,"unit":"hours","timezone":"America/New_York"}' ) );
		self::assertSame( '2026-03-14T12:00:00-04:00', self::raw( 'date.add', $before, '{"amount":1,"unit":"weeks","timezone":"America/New_York"}' ) );
		self::assertSame( '2026-03-08T03:30:00-04:00', self::raw( 'date.add', DataValue::datetime( '2026-03-07T02:30:00-05:00' ), '{"amount":1,"unit":"days","timezone":"America/New_York"}' ), 'A time that does not exist moves forward by the gap.' );

		self::assertSame( '2026-12-16T05:59:30+00:00', self::raw( 'date.add', DataValue::datetime( '2026-12-16T06:00:00Z' ), '{"amount":-30,"unit":"seconds"}' ), 'The site timezone by default.' );
		self::assertSame( '2026-12-16T06:01:00.123456789+00:00', self::raw( 'date.add', DataValue::datetime( '2026-12-16T06:00:00.123456789Z' ), '{"amount":1,"unit":"minutes","timezone":"UTC"}' ), 'All nine fraction digits are kept.' );
		self::assertSame( 'webhook_craft_date_out_of_range@/transforms/0', self::failure( 'date.add', DataValue::datetime( '9999-12-31T00:00:00Z' ), '{"amount":1,"unit":"years","timezone":"UTC"}' ) );
		self::assertSame( 'webhook_craft_date_out_of_range@/transforms/0', self::failure( 'date.add', DataValue::datetime( '0001-01-01T00:00:00Z' ), '{"amount":-1,"unit":"days","timezone":"UTC"}' ) );
		self::assertSame( 'webhook_craft_invalid_timezone@/transforms/0/options', self::failure( 'date.add', DataValue::datetime( '2026-12-16T06:00:00Z' ), '{"amount":1,"unit":"days","timezone":"Mars/Olympus"}' ) );
	}

	public function test_phone_normalize(): void {
		self::assertSame( '+919876543210', self::raw( 'phone.normalize', DataValue::string( '98765 43210' ), '{"region":"IN"}' ) );
		self::assertSame( '+919876543210', self::raw( 'phone.normalize', DataValue::string( '09876543210' ), '{"region":"IN"}' ), 'The national trunk prefix.' );
		self::assertSame( '+919876543210', self::raw( 'phone.normalize', DataValue::string( '+91 98765-43210' ) ), 'International numbers need no region.' );
		self::assertSame( '+919876543210', self::raw( 'phone.normalize', DataValue::string( '+91 98765 43210' ), '{"region":"US"}' ), 'The written country code wins.' );
		self::assertSame( '+16502530000', self::raw( 'phone.normalize', DataValue::string( '(650) 253-0000' ), '{"region":"US"}' ) );
		self::assertSame( '442079460000', self::raw( 'phone.normalize', DataValue::string( '020 7946 0000' ), '{"region":"GB","format":"digits"}' ) );

		self::assertSame( 'webhook_craft_invalid_phone@/transforms/0', self::failure( 'phone.normalize', DataValue::string( '9876543210' ) ), 'A national number needs a region; +91 is never assumed.' );
		self::assertSame( 'webhook_craft_invalid_phone@/transforms/0', self::failure( 'phone.normalize', DataValue::string( '12345' ), '{"region":"IN"}' ) );
		self::assertSame( 'webhook_craft_invalid_phone@/transforms/0', self::failure( 'phone.normalize', DataValue::string( 'call me' ), '{"region":"IN"}' ) );
		self::assertSame( 'webhook_craft_invalid_phone@/transforms/0', self::failure( 'phone.normalize', DataValue::string( str_repeat( '9', 65 ) ), '{"region":"IN"}' ) );
		self::assertSame( 'webhook_craft_invalid_region@/transforms/0/options', self::failure( 'phone.normalize', DataValue::string( '98765 43210' ), '{"region":"QQ"}' ) );
		self::assertSame( 'webhook_craft_invalid_region@/transforms/0/options', self::failure( 'phone.normalize', DataValue::string( '98765 43210' ), '{"region":"in"}' ), 'Regions are upper-case ISO 3166 codes.' );
	}

	public function test_e164_reads_a_number_with_its_own_country_or_gives_null(): void {
		self::assertSame( '+12175550142', PhoneNormalize::e164( '2175550142', 'US' ) );
		self::assertSame( '+919876543210', PhoneNormalize::e164( ' 98765 43210 ', 'IN' ) );
		self::assertSame( '+919876543210', PhoneNormalize::e164( '+91 98765 43210', 'US' ), 'A written country code wins.' );
		self::assertSame( '+919876543210', PhoneNormalize::e164( '+919876543210', '' ), 'No country: only a full number is read.' );
		self::assertNull( PhoneNormalize::e164( '9876543210', '' ) );
		self::assertNull( PhoneNormalize::e164( '9876543210', 'XX' ) );
		self::assertNull( PhoneNormalize::e164( '12345', 'IN' ) );
		self::assertNull( PhoneNormalize::e164( '', 'IN' ) );
		self::assertNull( PhoneNormalize::e164( str_repeat( '9', 65 ), 'IN' ) );
		self::assertNull( PhoneNormalize::e164( "98765\xff43210", 'IN' ), 'Invalid UTF-8.' );
	}

	public function test_phone_normalize_uses_the_bundled_copy_only(): void {
		self::assertFalse( class_exists( 'libphonenumber\PhoneNumberUtil' ), 'The original class name is never defined or aliased (D54).' );
		self::assertTrue( class_exists( 'WPVibes\WebhookCraft\Vendor\libphonenumber\PhoneNumberUtil' ) );
	}

	public function test_phone_normalize_is_unavailable_without_mbstring_and_iconv(): void {
		$unavailable = new PhoneNormalize( false );
		$options     = array( 'region' => DataValue::string( 'IN' ) );
		$context     = new TransformContext( 'en_US', new DateTimeZone( 'UTC' ), new FixedClock() );
		$stages      = array(
			'publish' => static fn () => $unavailable->validate_options( $options ),
			'runtime' => static fn () => $unavailable->transform( DataValue::string( '98765 43210' ), $options, $context ),
		);
		foreach ( $stages as $stage => $call ) {
			try {
				$call();
				self::fail( 'The ' . $stage . ' check passed without the extensions.' );
			} catch ( TransformException $e ) {
				self::assertSame( 'webhook_craft_phone_unavailable', $e->getMessage(), $stage );
			}
		}

		self::assertSame( '+919876543210', ( new PhoneNormalize( true ) )->transform( DataValue::string( '98765 43210' ), $options, $context )->raw() );
		self::assertSame( extension_loaded( 'mbstring' ) || extension_loaded( 'iconv' ), PhoneNormalize::host_supports() );
	}

	public function test_the_mbstring_polyfill_matches_the_extension_on_phone_input(): void {
		self::assertSame( '+919876543210', self::raw( 'phone.normalize', DataValue::string( '０９８７６ ５４３２１０' ), '{"region":"IN"}' ), 'Full-width digits go through the mb_* calls.' );

		// Without mbstring, the library's mb_strlen, mb_substr and mb_strtoupper calls are the polyfill's (D57).
		foreach ( array( '+91 98765-43210', '０９８７６ ５４３２１０', '+९१ ९८७६५', 'tel:+1-650-253-0000;ext=12', "\u{FF0B}44 ab" ) as $text ) {
			self::assertSame( mb_strlen( $text, 'UTF-8' ), Mbstring::mb_strlen( $text, 'UTF-8' ), $text );
			self::assertSame( mb_strlen( $text ), Mbstring::mb_strlen( $text ), $text );
			$length = mb_strlen( $text, 'UTF-8' );
			for ( $i = 0; $i < $length; $i++ ) {
				$character = mb_substr( $text, $i, 1, 'UTF-8' );
				self::assertSame( $character, Mbstring::mb_substr( $text, $i, 1, 'UTF-8' ), $text );
				self::assertSame( mb_strtoupper( $character, 'UTF-8' ), Mbstring::mb_strtoupper( $character, 'UTF-8' ), $text );
			}
		}
	}

	public function test_collection_sum_is_exact(): void {
		self::assertSame( '849.00', self::raw( 'collection.sum', DataValue::list_of( array( DataValue::decimal( '598.00' ), DataValue::decimal( '251.00' ) ) ) ) );
		self::assertSame( '3', self::raw( 'collection.sum', DataValue::list_of( array( DataValue::integer( 2 ), DataValue::integer( 1 ) ) ) ) );
		self::assertSame( '3.25', self::raw( 'collection.sum', DataValue::list_of( array( DataValue::decimal( '1.5' ), DataValue::integer( 2 ), DataValue::decimal( '-0.25' ) ) ) ) );
		self::assertSame( '0.3', self::raw( 'collection.sum', DataValue::list_of( array( DataValue::decimal( '0.1' ), DataValue::decimal( '0.2' ) ) ) ), 'No binary floating point.' );
		self::assertSame( '0', self::raw( 'collection.sum', DataValue::list_of( array() ) ), 'An empty list sums to zero.' );
		self::assertSame( 'webhook_craft_collection_item_not_number@/transforms/0', self::failure( 'collection.sum', self::strings( '1' ) ), 'Text is not a number.' );
		self::assertSame( 'webhook_craft_collection_item_not_number@/transforms/0', self::failure( 'collection.sum', DataValue::list_of( array( DataValue::null() ) ) ) );
	}

	public function test_collection_unique_is_typed_and_stable(): void {
		self::assertSame( '["A","B"]', self::json( self::run_transform( 'collection.unique', self::strings( 'A', 'B', 'A' ) ) ) );
		self::assertSame( '[1,"1",true]', self::json( self::run_transform( 'collection.unique', DataValue::list_of( array( DataValue::integer( 1 ), DataValue::string( '1' ), DataValue::integer( 1 ), DataValue::boolean( true ) ) ) ) ), 'Typed equality.' );
		self::assertSame( '["1.0","1.00"]', self::json( self::run_transform( 'collection.unique', DataValue::list_of( array( DataValue::decimal( '1.0' ), DataValue::decimal( '1.00' ), DataValue::decimal( '1.0' ) ) ) ) ), 'Exact decimal text.' );

		$a = DataValue::object_of( array( 'x' => DataValue::integer( 1 ) ) );
		$b = DataValue::object_of( array( 'x' => DataValue::string( '1' ) ) );
		self::assertSame( '[{"x":1},{"x":"1"},[]]', self::json( self::run_transform( 'collection.unique', DataValue::list_of( array( $a, $b, $a, DataValue::list_of( array() ), DataValue::list_of( array() ) ) ) ) ) );
		self::assertSame( '[]', self::json( self::run_transform( 'collection.unique', DataValue::list_of( array() ) ) ) );
		self::assertSame( '["a,b","a","b"]', self::json( self::run_transform( 'collection.unique', self::strings( 'a,b', 'a', 'b' ) ) ), 'No key collisions from joined text.' );
	}
}
