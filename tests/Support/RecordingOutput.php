<?php
/**
 * Recorded WP-CLI output.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use RuntimeException;
use WPVibes\WebhookCraft\Cli\OutputInterface;

/**
 * Keeps what a command prints. An error ends the command, as WP-CLI's does, by throwing
 * a RuntimeException whose message is the code; a nonzero exit status in WP-CLI.
 */
final class RecordingOutput implements OutputInterface {

	/**
	 * Lines printed.
	 *
	 * @var list<string>
	 */
	public array $lines = array();

	/**
	 * Questions asked.
	 *
	 * @var list<string>
	 */
	public array $asked = array();

	/**
	 * Records a line.
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void {
		$this->lines[] = $text;
	}

	/**
	 * Ends the command.
	 *
	 * @param string $code Stable code.
	 * @throws RuntimeException Always.
	 */
	public function error( string $code ): never {
		throw new RuntimeException( esc_html( $code ) );
	}

	/**
	 * Records the question and answers yes.
	 *
	 * @param string               $question   Question.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function confirm( string $question, array $assoc_args ): void {
		unset( $assoc_args );
		$this->asked[] = $question;
	}
}
