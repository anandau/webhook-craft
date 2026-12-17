<?php
/**
 * Test-only double for `phone.normalize`.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use LogicException;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * Fixture double registered under `phone.normalize` for the checkpoint 1C pilot fixture only
 * (docs/PHASE_1_PLAN.md, decision D6). It is not a normalizer: it returns the one expected
 * value for the one synthetic input and fails for anything else. It lives in tests/Support,
 * never in src/, and the plugin never registers it. The real transformer ships in Phase 4,
 * when the same fixture must pass with it and this double is removed.
 */
final class PhoneNormalizeFixtureDouble implements TransformerInterface {

	public const INPUT  = '9876543210';
	public const OUTPUT = '+919876543210';

	/**
	 * Calls with anything other than the synthetic input and options.
	 *
	 * @var int
	 */
	public int $unexpected_calls = 0;

	/**
	 * Calls that returned the expected value.
	 *
	 * @var int
	 */
	public int $calls = 0;

	/**
	 * Same definition as the pilot catalog's `phone.normalize` entry.
	 */
	public function definition(): TransformerDefinition {
		return new TransformerDefinition(
			'phone.normalize',
			'Normalize phone (fixture double)',
			'Test-only: returns the expected value for the synthetic pilot input.',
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
						'type' => 'string',
						'enum' => array( 'E164', 'digits' ),
					),
				),
				'required'   => array( 'region' ),
			)
		);
	}

	/**
	 * Options are checked by the schema; the double adds nothing.
	 *
	 * @param array<string, mixed> $options Options.
	 */
	public function validate_options( array $options ): void {
	}

	/**
	 * Returns the expected value for the synthetic input, and fails otherwise.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws LogicException For any other input or options.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$region = $options['region'] ?? null;
		$format = $options['format'] ?? null;

		$expected = ValueType::STRING === $input->type() && self::INPUT === $input->raw()
			&& $region instanceof DataValue && 'IN' === $region->raw()
			&& $format instanceof DataValue && 'E164' === $format->raw();

		if ( ! $expected ) {
			++$this->unexpected_calls;
			throw new LogicException( 'phone_normalize_fixture_double_unexpected_input' );
		}

		++$this->calls;

		return DataValue::string( self::OUTPUT );
	}
}
