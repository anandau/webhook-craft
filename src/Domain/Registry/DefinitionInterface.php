<?php
/**
 * Registry definition contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

/**
 * A machine-readable registry definition (ARCHITECTURE.md §21.1). The catalog served to the
 * admin UI, REST clients and future agents is generated from these definitions server-side.
 */
interface DefinitionInterface {

	/**
	 * Stable ID.
	 */
	public function id(): string;

	/**
	 * Catalog projection containing only JSON-serializable, non-secret values.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array;
}
