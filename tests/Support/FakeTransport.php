<?php
/**
 * Fake transport.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use WPVibes\WebhookCraft\Application\Execution\OutboundRequest;
use WPVibes\WebhookCraft\Application\Execution\TransportInterface;
use WPVibes\WebhookCraft\Application\Execution\TransportResult;

/**
 * Records every request and answers with scripted results, in order; nothing leaves the
 * process. With the script exhausted it answers 200.
 */
final class FakeTransport implements TransportInterface {

	/**
	 * Requests received.
	 *
	 * @var list<OutboundRequest>
	 */
	public array $requests = array();

	/**
	 * Called with each request before it is answered.
	 *
	 * @var (\Closure(OutboundRequest): void)|null
	 */
	public ?\Closure $during = null;

	/**
	 * Constructor.
	 *
	 * @param array $results Results to return, in order.
	 * @phpstan-param list<TransportResult> $results
	 */
	public function __construct( private array $results = array() ) {
	}

	/**
	 * Records the request and returns the next result.
	 *
	 * @param OutboundRequest $request Request.
	 */
	public function send( OutboundRequest $request ): TransportResult {
		$this->requests[] = $request;
		if ( null !== $this->during ) {
			( $this->during )( $request );
		}

		return array_shift( $this->results ) ?? TransportResult::response( 200, null, 5 );
	}
}
