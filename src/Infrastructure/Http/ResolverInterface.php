<?php
/**
 * Name resolution contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Http;

/**
 * Resolves a destination host name to its addresses before sending (ARCHITECTURE.md §10;
 * ADR-0018). Tests use a fake: no test resolves a real name.
 */
interface ResolverInterface {

	/**
	 * Every IPv4 (A) and IPv6 (AAAA) address of a host name, or null when it could not be
	 * resolved completely. An empty list is never returned.
	 *
	 * @param string $host Lowercase host name, not an IP literal.
	 * @return list<string>|null
	 */
	public function resolve( string $host ): ?array;
}
