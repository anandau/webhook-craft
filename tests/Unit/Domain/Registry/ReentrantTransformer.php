<?php
/**
 * Transformer test double whose definition runs a callback, to register from inside a registration.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Registry;

use Closure;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * Identity transformer that runs a callback the first time its definition is read.
 */
final class ReentrantTransformer implements TransformerInterface {

	/**
	 * Whether the callback has run.
	 *
	 * @var bool
	 */
	private bool $ran = false;

	/**
	 * Constructor.
	 *
	 * @param string  $id     Stable ID.
	 * @param Closure $inside Runs inside the first definition() call.
	 */
	public function __construct( private readonly string $id, private readonly Closure $inside ) {
	}

	/**
	 * Definition; runs the callback once.
	 */
	public function definition(): TransformerDefinition {
		if ( ! $this->ran ) {
			$this->ran = true;
			( $this->inside )();
		}

		return new TransformerDefinition( $this->id, 'Reentrant', 'Test double.', 'test', array( ValueType::STRING ), array( ValueType::STRING ) );
	}

	/**
	 * Accepts any options.
	 *
	 * @param array<string, mixed> $options Options.
	 */
	public function validate_options( array $options ): void {
	}

	/**
	 * Returns input unchanged.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		return $input;
	}
}
