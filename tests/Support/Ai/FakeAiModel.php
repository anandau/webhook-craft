<?php
/**
 * The fake provider's model.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support\Ai;

use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * Returns $reply in memory and keeps each call's prompt and configuration.
 */
final class FakeAiModel implements ModelInterface, TextGenerationModelInterface {

	/**
	 * The reply text.
	 *
	 * @var string
	 */
	public static string $reply = '';

	/**
	 * Calls received: the prompt messages and the configuration.
	 *
	 * @var list<array{prompt: list<Message>, config: ModelConfig}>
	 */
	public static array $calls = array();

	/**
	 * Configuration.
	 *
	 * @var ModelConfig
	 */
	private ModelConfig $config;

	/**
	 * Sets the reply and forgets earlier calls.
	 *
	 * @param string $reply Reply text.
	 */
	public static function reset( string $reply ): void {
		self::$reply = $reply;
		self::$calls = array();
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->config = new ModelConfig();
	}

	/**
	 * Metadata.
	 */
	public function metadata(): ModelMetadata {
		return FakeAiDirectory::metadata();
	}

	/**
	 * Provider metadata.
	 */
	public function providerMetadata(): ProviderMetadata {
		return FakeAiProvider::metadata();
	}

	/**
	 * Sets the configuration.
	 *
	 * @param ModelConfig $config Configuration.
	 */
	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	/**
	 * The configuration.
	 */
	public function getConfig(): ModelConfig {
		return $this->config;
	}

	/**
	 * Generates text in memory.
	 *
	 * @param Message[] $prompt Prompt messages.
	 * @phpstan-param list<Message> $prompt
	 */
	public function generateTextResult( array $prompt ): GenerativeAiResult {
		self::$calls[] = array(
			'prompt' => $prompt,
			'config' => $this->config,
		);

		return new GenerativeAiResult(
			'fake-result',
			array( new Candidate( new ModelMessage( array( new MessagePart( self::$reply ) ) ), FinishReasonEnum::stop() ) ),
			new TokenUsage( 120, 30, 150 ),
			FakeAiProvider::metadata(),
			FakeAiDirectory::metadata()
		);
	}
}
