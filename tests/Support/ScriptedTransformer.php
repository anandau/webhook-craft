<?php
/**
 * Transformer with scripted behaviour for pipeline tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use Closure;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * Runs a closure as its transform, and counts calls.
 */
final class ScriptedTransformer implements TransformerInterface {

	/**
	 * Number of transform() calls.
	 *
	 * @var int
	 */
	public int $calls = 0;

	/**
	 * Constructor.
	 *
	 * @param TransformerDefinition $definition   Definition.
	 * @param Closure               $script       Transform body.
	 * @param Closure|null          $options_rule Extra option rule.
	 *
	 * @phpstan-param Closure(DataValue): DataValue $script
	 * @phpstan-param (Closure(array<string, mixed>): void)|null $options_rule
	 */
	public function __construct(
		private readonly TransformerDefinition $definition,
		private readonly Closure $script,
		private readonly ?Closure $options_rule = null
	) {
	}

	/**
	 * Definition.
	 */
	public function definition(): TransformerDefinition {
		return $this->definition;
	}

	/**
	 * Applies the option rule, if any.
	 *
	 * @param array<string, mixed> $options Options.
	 */
	public function validate_options( array $options ): void {
		if ( null !== $this->options_rule ) {
			( $this->options_rule )( $options );
		}
	}

	/**
	 * Runs the script.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		++$this->calls;

		return ( $this->script )( $input );
	}
}
