<?php
/**
 * Transformer phone.normalize.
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
use WPVibes\WebhookCraft\Vendor\libphonenumber\NumberParseException;
use WPVibes\WebhookCraft\Vendor\libphonenumber\PhoneNumberFormat;
use WPVibes\WebhookCraft\Vendor\libphonenumber\PhoneNumberUtil;

/**
 * `phone.normalize`: a phone number in E.164 (`+919876543210`) or as its digits only
 * (`919876543210`), validated with the bundled libphonenumber metadata (D54, ADR-0024). A
 * number written without a country code needs `region`, the ISO 3166 country it is dialled
 * in; nothing is ever prefixed blindly. A number the metadata does not accept as valid is
 * `webhook_craft_invalid_phone`, never a guess. Extensions are not kept.
 *
 * The library needs PHP's `mbstring` extension, or else `iconv`, which the bundled mbstring
 * polyfill is built on (D57). On a host with neither, this transformer alone is unavailable:
 * publish and runtime refuse it with `webhook_craft_phone_unavailable`, and health reports it.
 */
final class PhoneNormalize extends BuiltinTransformer {

	private const MAX_INPUT_BYTES = 64;

	/**
	 * Whether the host can run the library.
	 *
	 * @var bool
	 */
	private readonly bool $available;

	/**
	 * Constructor.
	 *
	 * @param bool|null $available Whether the host can run the library; null detects it.
	 */
	public function __construct( ?bool $available = null ) {
		$this->available = $available ?? self::host_supports();
	}

	/**
	 * Whether this PHP has `mbstring`, or `iconv` for the polyfill (D57).
	 */
	public static function host_supports(): bool {
		return extension_loaded( 'mbstring' ) || extension_loaded( 'iconv' );
	}

	/**
	 * A phone number in E.164, read as dialled in `$region`; null when it is empty, too long,
	 * not valid for the metadata, or the host cannot run the library. Never a guess.
	 *
	 * @param string $text   The number as typed.
	 * @param string $region ISO 3166 country it is dialled in, such as `IN`.
	 */
	public static function e164( string $text, string $region ): ?string {
		$text = trim( $text );
		if ( '' === $text || strlen( $text ) > self::MAX_INPUT_BYTES || 1 !== preg_match( '//u', $text ) || ! self::host_supports() ) {
			return null;
		}

		$util = PhoneNumberUtil::getInstance();
		if ( ! in_array( $region, $util->getSupportedRegions(), true ) ) {
			// Without a known country, only a number written with its country code is read.
			$region = 'ZZ';
		}

		try {
			$number = $util->parse( $text, $region );
		} catch ( NumberParseException ) {
			return null;
		}

		return $util->isValidNumber( $number ) ? $util->format( $number, PhoneNumberFormat::E164 ) : null;
	}

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'phone.normalize',
			'Normalize phone',
			'Validates a phone number and writes it in international E.164 form.',
			'phone',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'region' => array(
						'type'      => 'string',
						'minLength' => 2,
						'maxLength' => 2,
					),
					'format' => array(
						'type'    => 'string',
						'enum'    => array( 'E164', 'digits' ),
						'default' => 'E164',
					),
				),
			),
			false,
			array(
				array(
					'input'   => '98765 43210',
					'options' => array(
						'region' => 'IN',
						'format' => 'E164',
					),
					'output'  => '+919876543210',
				),
			)
		);
	}

	/**
	 * The region must be one the metadata supports.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When it is not, or the host cannot run the library.
	 */
	public function validate_options( array $options ): void {
		if ( ! $this->available ) {
			throw new TransformException( 'webhook_craft_phone_unavailable' );
		}
		if ( null !== self::option( $options, 'region' ) && ! in_array( self::string_option( $options, 'region', '' ), PhoneNumberUtil::getInstance()->getSupportedRegions(), true ) ) {
			throw new TransformException( 'webhook_craft_invalid_region' );
		}
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the number is not valid, or the host cannot run the library.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$this->validate_options( $options );

		$text = self::text( $input );
		if ( strlen( $text ) > self::MAX_INPUT_BYTES ) {
			throw new TransformException( 'webhook_craft_invalid_phone' );
		}
		self::code_points( $text );

		$util = PhoneNumberUtil::getInstance();
		try {
			$number = $util->parse( $text, self::string_option( $options, 'region', 'ZZ' ) );
		} catch ( NumberParseException ) {
			throw new TransformException( 'webhook_craft_invalid_phone' );
		}

		if ( ! $util->isValidNumber( $number ) ) {
			throw new TransformException( 'webhook_craft_invalid_phone' );
		}

		$e164 = $util->format( $number, PhoneNumberFormat::E164 );

		return DataValue::string( 'digits' === self::string_option( $options, 'format', 'E164' ) ? ltrim( $e164, '+' ) : $e164 );
	}
}
