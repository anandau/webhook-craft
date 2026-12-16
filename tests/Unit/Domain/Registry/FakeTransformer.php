<?php
/**
 * Fake transformer test double.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * Identity transformer used only to exercise registry mechanics. It is not a catalog entry.
 */
final class FakeTransformer implements TransformerInterface {

	/**
	 * Constructor.
	 *
	 * @param string $id Stable ID.
	 */
	public function __construct( private readonly string $id ) {
	}

	/**
	 * Definition.
	 */
	public function definition(): TransformerDefinition {
		return new TransformerDefinition( $this->id, 'Fake', 'Test double.', 'test', array( ValueType::STRING ), array( ValueType::STRING ) );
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
