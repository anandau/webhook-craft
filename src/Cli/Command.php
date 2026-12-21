<?php
/**
 * WP-CLI commands.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Cli;

use Throwable;
use WP_CLI;

/**
 * Operates Webhook Craft from the command line (ARCHITECTURE.md §15; D69).
 *
 * Never prints a secret, a URL or a payload, and never sends a request.
 */
final class Command {

	/**
	 * Constructor.
	 *
	 * @param Operations      $operations What the commands do.
	 * @param OutputInterface $output     Where they write.
	 */
	public function __construct( private readonly Operations $operations, private readonly OutputInterface $output ) {
	}

	/**
	 * Registers `wp webhook-craft` when running under WP-CLI.
	 *
	 * @param Operations $operations What the commands do.
	 */
	public static function register( Operations $operations ): void {
		if ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'webhook-craft', new self( $operations, new WpCliOutput() ) );
		}
	}

	/**
	 * Shows the plugin's health as JSON: schema, master key, send gate, queue, scheduler and
	 * retention. Codes, counts and times only.
	 *
	 * ## EXAMPLES
	 *
	 *     wp webhook-craft health
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options (none).
	 */
	public function health( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$this->run( fn (): array => $this->operations->health() );
	}

	/**
	 * Repairs the queue once: deliveries stuck in sending become unknown (never resent), and
	 * due deliveries are scheduled again while sending is allowed. When a step fails, the
	 * counts so far are printed and the command fails with the step's code.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : Rows per step, 1 to 500.
	 * ---
	 * default: 100
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp webhook-craft reconcile --limit=100
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function reconcile( array $args, array $assoc_args ): void {
		unset( $args );
		$limit = $assoc_args['limit'] ?? '100';
		if ( ! is_string( $limit ) || 1 !== preg_match( '/^[1-9][0-9]{0,2}\z/', $limit ) ) {
			$this->output->error( 'webhook_craft_limit_invalid' );
		}
		$this->run( fn (): array => $this->operations->reconcile( (int) $limit ) );
	}

	/**
	 * Runs one retention pass: cancels deliveries waiting longer than 7 days and deletes
	 * finished deliveries older than the retention period, in batches. Run it again for more.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would be cancelled and deleted; change nothing.
	 *
	 * [--yes]
	 * : Delete without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp webhook-craft prune --dry-run
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function prune( array $args, array $assoc_args ): void {
		unset( $args );
		$dry_run = true === ( $assoc_args['dry-run'] ?? false );
		if ( ! $dry_run ) {
			$this->output->confirm( 'Delete finished deliveries older than the retention period, and cancel deliveries waiting longer than 7 days?', $assoc_args );
		}
		$this->run( fn (): array => $this->operations->prune( $dry_run ) );
	}

	/**
	 * Pauses all sending. Events are still captured and wait.
	 *
	 * ## EXAMPLES
	 *
	 *     wp webhook-craft pause
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options (none).
	 */
	public function pause( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$this->run( fn (): array => $this->operations->pause() );
	}

	/**
	 * Resumes sending, as the settings screen does.
	 *
	 * ## OPTIONS
	 *
	 * --confirm
	 * : Confirms that sending may resume.
	 *
	 * [--waiting=<waiting>]
	 * : What to do with deliveries that waited meanwhile; required when there are any.
	 * ---
	 * options:
	 *   - send
	 *   - cancel
	 * ---
	 *
	 * [--record-origin]
	 * : Record this site's current address as its own, after a move or a copy.
	 *
	 * ## EXAMPLES
	 *
	 *     wp webhook-craft resume --confirm --waiting=send
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function resume( array $args, array $assoc_args ): void {
		unset( $args );
		$waiting = $assoc_args['waiting'] ?? null;
		$this->run(
			fn (): array => $this->operations->resume(
				true === ( $assoc_args['confirm'] ?? false ),
				is_string( $waiting ) ? $waiting : null,
				true === ( $assoc_args['record-origin'] ?? false )
			)
		);
	}

	/**
	 * Prints an operation's result as JSON. A failure ends the command with its stable code and
	 * a nonzero exit status; a result that lists errors is printed first, for its counts.
	 *
	 * @param callable $operation The operation.
	 * @phpstan-param callable(): array<string, mixed> $operation
	 */
	private function run( callable $operation ): void {
		try {
			$result = $operation();
		} catch ( Throwable $e ) {
			$message = $e->getMessage();
			$this->output->error( 1 === preg_match( '/^webhook_craft_[a-z0-9_]+\z/', $message ) ? $message : 'webhook_craft_command_failed' );
		}

		$this->output->line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

		$errors = $result['errors'] ?? array();
		if ( is_array( $errors ) && isset( $errors[0] ) && is_string( $errors[0] ) ) {
			$this->output->error( $errors[0] );
		}
	}
}
