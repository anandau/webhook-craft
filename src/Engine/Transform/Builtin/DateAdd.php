<?php
/**
 * Transformer date.add.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use DateTimeImmutable;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;

/**
 * `date.add`: adds `amount` (negative to subtract) of a unit to a datetime.
 *
 * - `seconds`, `minutes` and `hours` are elapsed time: 24 hours is always 86,400 seconds.
 * - `days` and `weeks` keep the wall-clock time in the IANA `timezone` (the site timezone when
 *   not given), across daylight saving changes. A wall-clock time that does not exist that day
 *   moves forward by the gap.
 * - `months` and `years` keep the day of the month, or the month's last day when it is
 *   shorter: 31 January plus one month is 28 or 29 February.
 *
 * The result is written with the timezone's offset that day and keeps the input's fraction of
 * a second. A result outside the years 0001–9999 is `webhook_craft_date_out_of_range`.
 */
final class DateAdd extends BuiltinTransformer {

	private const UNITS = array( 'seconds', 'minutes', 'hours', 'days', 'weeks', 'months', 'years' );

	private const SECONDS = array(
		'seconds' => 1,
		'minutes' => 60,
		'hours'   => 3600,
	);

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'date.add',
			'Add time',
			'Adds or subtracts a time span from a date and time.',
			'date',
			array( ValueType::DATETIME ),
			array( ValueType::DATETIME ),
			array(
				'type'       => 'object',
				'properties' => array(
					'amount'   => array(
						'type'    => 'integer',
						'minimum' => -1000000,
						'maximum' => 1000000,
					),
					'unit'     => array(
						'type' => 'string',
						'enum' => self::UNITS,
					),
					'timezone' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 64,
					),
				),
				'required'   => array( 'amount', 'unit' ),
			),
			false,
			array(
				array(
					'input'       => '2026-01-31T10:00:00+05:30',
					'input_type'  => 'datetime',
					'options'     => array(
						'amount'   => 1,
						'unit'     => 'months',
						'timezone' => 'Asia/Kolkata',
					),
					'output'      => '2026-02-28T10:00:00+05:30',
					'output_type' => 'datetime',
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
	 * @throws TransformException When the input is not a datetime, or the result is out of range.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$value  = DateTimeValue::of( $input );
		$amount = self::integer_option( $options, 'amount', 0 );
		$unit   = self::string_option( $options, 'unit', '' );
		$local  = $value->moment->setTimezone( self::timezone( $options, $context ) );

		if ( isset( self::SECONDS[ $unit ] ) ) {
			$moment = ( new DateTimeImmutable( '@' . ( $local->getTimestamp() + $amount * self::SECONDS[ $unit ] ) ) )->setTimezone( $local->getTimezone() );
		} elseif ( 'days' === $unit || 'weeks' === $unit ) {
			$days   = 'weeks' === $unit ? 7 * $amount : $amount;
			$date   = $local->setTime( 12, 0 )->setDate( intval( $local->format( 'Y' ) ), intval( $local->format( 'n' ) ), intval( $local->format( 'j' ) ) + $days );
			$moment = self::wall_clock( $local, intval( $date->format( 'Y' ) ), intval( $date->format( 'n' ) ), intval( $date->format( 'j' ) ) );
		} elseif ( 'months' === $unit || 'years' === $unit ) {
			$months = intval( $local->format( 'Y' ) ) * 12 + intval( $local->format( 'n' ) ) - 1 + ( 'years' === $unit ? 12 * $amount : $amount );
			$year   = intdiv( $months, 12 );
			$month  = $months % 12 + 1;
			if ( $months < 0 || $year < 1 || $year > 9999 ) {
				throw new TransformException( 'webhook_craft_date_out_of_range' );
			}
			$last   = intval( $local->setTime( 12, 0 )->setDate( $year, $month, 1 )->format( 't' ) );
			$moment = self::wall_clock( $local, $year, $month, min( intval( $local->format( 'j' ) ), $last ) );
		} else {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		return DateTimeValue::write( $moment, $value->fraction );
	}

	/**
	 * The moment showing `$local`'s wall-clock time on another date in the same zone. A time
	 * that does not exist that day (a daylight saving gap) moves forward by the gap, and an
	 * ambiguous one takes the first occurrence.
	 *
	 * @param DateTimeImmutable $local Moment in the zone.
	 * @param int               $year  Year.
	 * @param int               $month Month.
	 * @param int               $day   Day.
	 * @throws TransformException When the date is out of range.
	 */
	private static function wall_clock( DateTimeImmutable $local, int $year, int $month, int $day ): DateTimeImmutable {
		if ( $year < 1 || $year > 9999 ) {
			throw new TransformException( 'webhook_craft_date_out_of_range' );
		}

		return new DateTimeImmutable( sprintf( '%04d-%02d-%02d ', $year, $month, $day ) . $local->format( 'H:i:s' ), $local->getTimezone() );
	}
}
