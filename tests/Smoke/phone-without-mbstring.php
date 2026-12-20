<?php
/**
 * Phone formatting on PHP without `mbstring` (decision D57, ADR-0024).
 *
 * CI runs this file with `php -n` (no extensions from php.ini), once with `iconv` loaded and
 * once without it, because PHPUnit itself needs `mbstring`. It prints which case it checked,
 * and CI compares that line, so a run on the wrong PHP setup fails instead of passing:
 *
 * - `iconv` only: the bundled `symfony/polyfill-mbstring` provides the library's `mb_*`
 *   calls, and phone numbers normalize as they do with the extension.
 * - neither: `phone.normalize` is refused at publish and at runtime with
 *   `webhook_craft_phone_unavailable`, and nothing fails fatally.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\PhoneNormalize;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once dirname( __DIR__, 2 ) . '/vendor-prefixed/autoload.php';

/**
 * Runs the check for the extensions this PHP has, and prints which case passed.
 *
 * @throws RuntimeException When phone formatting does not behave as D57 requires.
 */
function webhook_craft_phone_without_mbstring(): void {
	if ( extension_loaded( 'mbstring' ) ) {
		throw new RuntimeException( 'This check needs PHP without mbstring: run it with php -n.' );
	}

	$phone   = new PhoneNormalize();
	$context = new TransformContext( 'en_US', new DateTimeZone( 'UTC' ), new FixedClock() );
	$options = array( 'region' => DataValue::string( 'IN' ) );

	if ( extension_loaded( 'iconv' ) ) {
		if ( ! PhoneNormalize::host_supports() ) {
			throw new RuntimeException( 'iconv is loaded, yet phone formatting reports unavailable.' );
		}
		$phone->validate_options( $options );
		$cases = array(
			array( '98765 43210', '+919876543210' ),
			array( '０９８７６ ５４３２１０', '+919876543210' ),
			array( '+44 20 7946 0000', '+442079460000' ),
		);
		foreach ( $cases as list( $input, $expected ) ) {
			if ( $expected !== $phone->transform( DataValue::string( $input ), $options, $context )->raw() ) {
				throw new RuntimeException( 'A phone number normalized differently on the mbstring polyfill.' );
			}
		}
		try {
			$phone->transform( DataValue::string( '12345' ), $options, $context );
			throw new RuntimeException( 'An invalid number was accepted on the mbstring polyfill.' );
		} catch ( TransformException $e ) {
			if ( 'webhook_craft_invalid_phone' !== $e->getMessage() ) {
				throw new RuntimeException( 'An invalid number failed with an unexpected code on the mbstring polyfill.' );
			}
		}
		echo "phone-without-mbstring: polyfill ok\n";
		return;
	}

	if ( PhoneNormalize::host_supports() ) {
		throw new RuntimeException( 'Neither extension is loaded, yet phone formatting reports available.' );
	}
	$stages = array(
		static fn () => $phone->validate_options( $options ),
		static fn () => $phone->transform( DataValue::string( '98765 43210' ), $options, $context ),
	);
	foreach ( $stages as $call ) {
		try {
			$call();
			throw new RuntimeException( 'phone.normalize ran without mbstring and iconv.' );
		} catch ( TransformException $e ) {
			if ( 'webhook_craft_phone_unavailable' !== $e->getMessage() ) {
				throw new RuntimeException( 'phone.normalize failed with an unexpected code without mbstring and iconv.' );
			}
		}
	}
	echo "phone-without-mbstring: unavailable ok\n";
}

webhook_craft_phone_without_mbstring();
