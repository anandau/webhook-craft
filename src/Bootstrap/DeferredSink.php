<?php
/**
 * Deferred event sink.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use Closure;
use Throwable;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * Builds the real sink only when the first event arrives, so requests without events pay
 * nothing, and keeps every error away from the WordPress action that fired the event.
 */
final class DeferredSink implements EventSinkInterface {

	/**
	 * The built sink.
	 *
	 * @var EventSinkInterface|null
	 */
	private ?EventSinkInterface $sink = null;

	/**
	 * Constructor.
	 *
	 * @param Closure        $factory Builds the sink.
	 * @param DispatchHealth $health  Failure record.
	 * @phpstan-param Closure(): EventSinkInterface $factory
	 */
	public function __construct( private readonly Closure $factory, private readonly DispatchHealth $health ) {
	}

	/**
	 * Passes the event on.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function emit( EventEnvelope $event ): void {
		try {
			$this->sink ??= ( $this->factory )();
			$this->sink->emit( $event );
		} catch ( Throwable $e ) {
			$message = $e->getMessage();
			$this->health->record( 1 === preg_match( '/^webhook_craft_[a-z0-9_]+\z/', $message ) ? $message : 'webhook_craft_dispatch_failed' );
		}
	}
}
