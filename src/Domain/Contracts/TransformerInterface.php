<?php
/**
 * Transformer contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\RegistrableInterface;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * A pure, deterministic converter (ARCHITECTURE.md §8): no filesystem, database, network or
 * arbitrary code. Non-deterministic model calls must never implement this interface
 * (docs/AI_READINESS.md, "Runtime AI later").
 */
interface TransformerInterface extends RegistrableInterface {

	/**
	 * Transformer definition.
	 */
	public function definition(): TransformerDefinition;

	/**
	 * Validates options; throws a typed domain exception with a stable code when invalid.
	 *
	 * @param array<string, mixed> $options Options.
	 */
	public function validate_options( array $options ): void;

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Validated options.
	 * @param TransformContext     $context Context.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue;
}
