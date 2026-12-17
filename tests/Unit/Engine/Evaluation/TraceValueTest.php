<?php
/**
 * Trace value tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Evaluation;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Engine\Evaluation\TraceValue;

/**
 * Covers the redacted value descriptions of the trace (ADR-0014, decision D8).
 */
final class TraceValueTest extends TestCase {

	public function test_standard_scalars_are_previewed_as_text(): void {
		$standard = Sensitivity::STANDARD;

		self::assertSame(
			array(
				'type'        => 'string',
				'sensitivity' => 'standard',
				'preview'     => 'INR',
			),
			TraceValue::describe( DataValue::string( 'INR' ), $standard )
		);
		self::assertSame( '42', TraceValue::describe( DataValue::integer( 42 ), $standard )['preview'] );
		self::assertSame( '849.00', TraceValue::describe( DataValue::decimal( '849.00' ), $standard )['preview'] );
		self::assertSame( '849.00', TraceValue::describe( DataValue::json_number( '849.00' ), $standard )['preview'] );
		self::assertSame( 'false', TraceValue::describe( DataValue::boolean( false ), $standard )['preview'] );
		self::assertSame( 'null', TraceValue::describe( DataValue::null(), $standard )['preview'] );
		self::assertSame( '2026-12-16T06:00:00Z', TraceValue::describe( DataValue::datetime( '2026-12-16T06:00:00Z' ), $standard )['preview'] );
		self::assertSame( '', TraceValue::describe( DataValue::string( '' ), $standard )['preview'] );
	}

	public function test_previews_are_cut_by_code_points(): void {
		$exact = str_repeat( 'ज', TraceValue::PREVIEW_CHARACTERS );

		self::assertSame( $exact, TraceValue::describe( DataValue::string( $exact ), Sensitivity::STANDARD )['preview'] );
		self::assertSame( $exact . '…', TraceValue::describe( DataValue::string( $exact . 'X' ), Sensitivity::STANDARD )['preview'] );
	}

	public function test_invalid_utf8_is_not_previewed(): void {
		self::assertArrayNotHasKey( 'preview', TraceValue::describe( DataValue::string( "Jodhpur\xC3" ), Sensitivity::STANDARD ) );
	}

	public function test_personal_values_are_redacted(): void {
		self::assertSame(
			array(
				'type'        => 'string',
				'sensitivity' => 'personal',
				'redacted'    => true,
			),
			TraceValue::describe( DataValue::string( '9876543210' ), Sensitivity::PERSONAL )
		);
		self::assertArrayNotHasKey( 'preview', TraceValue::describe( DataValue::null(), Sensitivity::PERSONAL ) );
	}

	public function test_containers_report_their_size_only(): void {
		$list = DataValue::list_of( array( DataValue::string( 'secret' ), DataValue::integer( 1 ) ) );

		self::assertSame(
			array(
				'type'        => 'array',
				'sensitivity' => 'standard',
				'count'       => 2,
			),
			TraceValue::describe( $list, Sensitivity::STANDARD )
		);
		self::assertSame( 0, TraceValue::describe( DataValue::object_of( array() ), Sensitivity::PERSONAL )['count'] );
	}

	public function test_missing_keeps_its_sensitivity_and_has_no_value(): void {
		self::assertSame(
			array(
				'type'        => 'missing',
				'sensitivity' => 'personal',
			),
			TraceValue::describe( DataValue::missing(), Sensitivity::PERSONAL )
		);
	}
}
