<?php
/**
 * Registrable extension contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

/**
 * Any trusted extension object that can be stored in a Registry.
 */
interface RegistrableInterface {

	/**
	 * The extension's definition.
	 */
	public function definition(): DefinitionInterface;
}
