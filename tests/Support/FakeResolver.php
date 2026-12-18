<?php
/**
 * Fake name resolution.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use WPVibes\WebhookCraft\Infrastructure\Http\ResolverInterface;

/**
 * Answers from a fixed table and records every name asked; nothing is looked up.
 */
final class FakeResolver implements ResolverInterface {

	/**
	 * Names asked, in order.
	 *
	 * @var list<string>
	 */
	public array $asked = array();

	/**
	 * Constructor.
	 *
	 * @param array<string, list<string>|null> $answers Addresses by name; null for a failure.
	 */
	public function __construct( private readonly array $answers = array() ) {
	}

	/**
	 * Resolves a name from the table.
	 *
	 * @param string $host Host name.
	 * @return list<string>|null
	 */
	public function resolve( string $host ): ?array {
		$this->asked[] = $host;

		return $this->answers[ $host ] ?? null;
	}
}
