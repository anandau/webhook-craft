<?php
/**
 * Stub transformer for validation tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use InvalidArgumentException;
use LogicException;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * Transformer that declares a definition for validation only. Execution is checkpoint 1B.
 */
final class StubTransformer implements TransformerInterface {

	/**
	 * Constructor.
	 *
	 * @param TransformerDefinition $definition  Definition.
	 * @param string|null           $reject_with Error code thrown by validate_options, if any.
	 */
	public function __construct(
		private readonly TransformerDefinition $definition,
		private readonly ?string $reject_with = null
	) {
	}

	/**
	 * Definition.
	 */
	public function definition(): TransformerDefinition {
		return $this->definition;
	}

	/**
	 * Rejects options when configured to.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws InvalidArgumentException When configured to reject.
	 */
	public function validate_options( array $options ): void {
		if ( null !== $this->reject_with ) {
			throw new InvalidArgumentException( $this->reject_with ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double; the code is asserted, never output.
		}
	}

	/**
	 * Not available before checkpoint 1B.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws LogicException Always.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		throw new LogicException( 'not_implemented_in_checkpoint_1a' );
	}
}
