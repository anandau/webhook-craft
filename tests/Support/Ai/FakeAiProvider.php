<?php
/**
 * A fake AI Client provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support\Ai;

use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;

/**
 * A provider for the WordPress AI Client (7.0+) that answers in memory, so the real adapter
 * can be tested end to end without a network. Its one model returns FakeAiModel::$reply.
 */
final class FakeAiProvider implements ProviderInterface {

	public const ID = 'webhook-craft-fake';

	/**
	 * Provider metadata.
	 */
	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( self::ID, 'Webhook Craft test provider', ProviderTypeEnum::cloud() );
	}

	/**
	 * A model.
	 *
	 * @param string           $model_id     Model ID.
	 * @param ModelConfig|null $model_config Configuration.
	 */
	public static function model( string $model_id, ?ModelConfig $model_config = null ): ModelInterface {
		$model = new FakeAiModel();
		if ( null !== $model_config ) {
			$model->setConfig( $model_config );
		}

		return $model;
	}

	/**
	 * Always configured.
	 */
	public static function availability(): ProviderAvailabilityInterface {
		return new FakeAiAvailability();
	}

	/**
	 * The one model.
	 */
	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new FakeAiDirectory();
	}
}
