<?php
/**
 * Datetime parsing for the date transformers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use DateTimeImmutable;
use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;

/**
 * A `datetime` value (RFC 3339, validated by DataValue) as a whole-second moment and its
 * fraction text. The fraction is kept as text, so up to nine digits survive `date.add`,
 * where PHP itself keeps only six.
 */
final class DateTimeValue {

	private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/';

	/**
	 * Constructor.
	 *
	 * @param DateTimeImmutable $moment   The moment, to the second, in the input's offset.
	 * @param string            $fraction The fraction of a second as written, with its dot, or "".
	 */
	private function __construct(
		public readonly DateTimeImmutable $moment,
		public readonly string $fraction
	) {
	}

	/**
	 * Parses a datetime input.
	 *
	 * @param DataValue $input Input.
	 * @throws TransformException When the input is not a datetime.
	 */
	public static function of( DataValue $input ): self {
		$raw = $input->raw();
		if ( ValueType::DATETIME !== $input->type() || ! is_string( $raw ) || 1 !== preg_match( self::PATTERN, $raw, $parts ) ) {
			throw new TransformException( 'webhook_craft_transform_type_mismatch' );
		}

		$offset = 'Z' === $parts[8] ? '+00:00' : $parts[8];
		$moment = ( new DateTimeImmutable( '@0' ) )
			->setTimezone( new DateTimeZone( $offset ) )
			->setDate( intval( $parts[1] ), intval( $parts[2] ), intval( $parts[3] ) )
			->setTime( intval( $parts[4] ), intval( $parts[5] ), intval( $parts[6] ) );

		return new self( $moment, $parts[7] );
	}

	/**
	 * Writes a moment as an RFC 3339 datetime with a fraction, refusing years outside
	 * 0001–9999 (DataValue's range).
	 *
	 * @param DateTimeImmutable $moment   Moment.
	 * @param string            $fraction Fraction with its dot, or "".
	 * @throws TransformException When the year is out of range.
	 */
	public static function write( DateTimeImmutable $moment, string $fraction ): DataValue {
		$year = intval( $moment->format( 'Y' ) );
		if ( $year < 1 || $year > 9999 ) {
			throw new TransformException( 'webhook_craft_date_out_of_range' );
		}

		return DataValue::datetime( sprintf( '%04d', $year ) . $moment->format( '-m-d\TH:i:s' ) . $fraction . $moment->format( 'P' ) );
	}
}
