<?php
/**
 * WP-CLI output.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Cli;

use WP_CLI;

/**
 * Writes through WP-CLI. Used only when running under WP-CLI.
 */
final class WpCliOutput implements OutputInterface {

	/**
	 * Prints a line.
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void {
		WP_CLI::line( $text );
	}

	/**
	 * Prints an error and exits with status 1.
	 *
	 * @param string $code Stable code.
	 */
	public function error( string $code ): never {
		WP_CLI::error( $code );
	}

	/**
	 * Asks for a yes, unless `--yes` was given.
	 *
	 * @param string               $question   Question.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function confirm( string $question, array $assoc_args ): void {
		WP_CLI::confirm( $question, $assoc_args );
	}
}
