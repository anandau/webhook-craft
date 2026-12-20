<?php
/**
 * Transformer date.format.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;

/**
 * `date.format`: a datetime as text, with a PHP date format (such as `d M Y, H:i`) in the IANA
 * `timezone`, or the site timezone when it is not given. Day and month names are English
 * whatever the site language. Fractions of a second beyond six digits are not shown.
 */
final class DateFormat extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'date.format',
			'Format date',
			'Writes a date and time as text in a chosen format and timezone.',
			'date',
			array( ValueType::DATETIME ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'format'   => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 64,
					),
					'timezone' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 64,
					),
				),
				'required'   => array( 'format' ),
			),
			false,
			array(
				array(
					'input'      => '2026-12-16T06:00:00Z',
					'input_type' => 'datetime',
					'options'    => array(
						'format'   => 'd M Y, H:i',
						'timezone' => 'Asia/Kolkata',
					),
					'output'     => '16 Dec 2026, 11:30',
				),
			)
		);
	}

	/**
	 * The timezone must be an IANA identifier.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When it is not.
	 */
	public function validate_options( array $options ): void {
		if ( null !== self::option( $options, 'timezone' ) ) {
			self::named_timezone( self::string_option( $options, 'timezone', '' ) );
		}
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the input is not a datetime, or the timezone is invalid.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$value  = DateTimeValue::of( $input );
		$micro  = substr( str_pad( ltrim( $value->fraction, '.' ), 6, '0' ), 0, 6 );
		$moment = $value->moment->setTime(
			intval( $value->moment->format( 'H' ) ),
			intval( $value->moment->format( 'i' ) ),
			intval( $value->moment->format( 's' ) ),
			intval( $micro )
		);

		return self::string_result( $moment->setTimezone( self::timezone( $options, $context ) )->format( self::string_option( $options, 'format', '' ) ) );
	}
}
