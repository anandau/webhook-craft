<?php
/**
 * The fake provider's models.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support\Ai;

use InvalidArgumentException;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * One text model that accepts every option with any value.
 */
final class FakeAiDirectory implements ModelMetadataDirectoryInterface {

	public const MODEL = 'fake-text-1';

	/**
	 * The models.
	 *
	 * @return list<ModelMetadata>
	 */
	public function listModelMetadata(): array {
		return array( self::metadata() );
	}

	/**
	 * Whether a model exists.
	 *
	 * @param string $model_id Model ID.
	 */
	public function hasModelMetadata( string $model_id ): bool {
		return self::MODEL === $model_id;
	}

	/**
	 * A model's metadata.
	 *
	 * @param string $model_id Model ID.
	 * @throws InvalidArgumentException For another model.
	 */
	public function getModelMetadata( string $model_id ): ModelMetadata {
		if ( self::MODEL !== $model_id ) {
			throw new InvalidArgumentException( 'unknown_model' );
		}

		return self::metadata();
	}

	/**
	 * The model's metadata.
	 */
	public static function metadata(): ModelMetadata {
		$options = array();
		foreach ( OptionEnum::cases() as $option ) {
			$options[] = new SupportedOption( $option );
		}

		return new ModelMetadata( self::MODEL, 'Fake text model', array( CapabilityEnum::textGeneration() ), $options );
	}
}
