<?php
/**
 * Where the WP-CLI commands write.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Cli;

/**
 * The few WP-CLI calls the commands make, behind an interface, so the commands' output and
 * exit behavior can be tested without WP-CLI.
 */
interface OutputInterface {

	/**
	 * Prints a line.
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void;

	/**
	 * Prints an error and ends the command with a nonzero exit status.
	 *
	 * @param string $code Stable code.
	 */
	public function error( string $code ): never;

	/**
	 * Asks for a yes, unless `--yes` was given; ends the command on a no.
	 *
	 * @param string               $question   Question.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function confirm( string $question, array $assoc_args ): void;
}
