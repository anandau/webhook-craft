<?php
/**
 * System name resolution.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Http;

/**
 * Resolves names with PHP's `dns_get_record()`, asking for A and AAAA records separately.
 * Both lookups must succeed: a failed lookup is not an empty answer, so a name is never
 * judged on half of its addresses.
 */
final class SystemResolver implements ResolverInterface {

	/**
	 * Resolves a host name.
	 *
	 * @param string $host Lowercase host name.
	 * @return list<string>|null
	 */
	public function resolve( string $host ): ?array {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}

		$addresses = array();
		foreach ( array( array( DNS_A, 'ip' ), array( DNS_AAAA, 'ipv6' ) ) as list( $type, $member ) ) {
			$records = self::records( $host, $type );
			if ( null === $records ) {
				return null;
			}

			foreach ( $records as $record ) {
				if ( is_array( $record ) && isset( $record[ $member ] ) && is_string( $record[ $member ] ) && false !== filter_var( $record[ $member ], FILTER_VALIDATE_IP ) ) {
					$addresses[] = $record[ $member ];
				}
			}
		}

		return array() === $addresses ? null : array_values( array_unique( $addresses ) );
	}

	/**
	 * The records of one type, or null when the lookup failed. A failed lookup's warning names
	 * no host.
	 *
	 * @param string $host Host name.
	 * @param int    $type `DNS_A` or `DNS_AAAA`.
	 * @return array<mixed>|null
	 */
	private static function records( string $host, int $type ): ?array {
		$records = dns_get_record( $host, $type );

		return is_array( $records ) ? $records : null;
	}
}
