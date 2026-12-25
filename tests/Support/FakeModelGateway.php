<?php
/**
 * Fake model gateway.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use LogicException;
use WPVibes\WebhookCraft\Integrations\Ai\AiFailure;
use WPVibes\WebhookCraft\Integrations\Ai\ModelGateway;
use WPVibes\WebhookCraft\Integrations\Ai\ModelReply;
use WPVibes\WebhookCraft\Integrations\Ai\ModelRequest;

/**
 * Answers model requests from a script: each step is reply text, or an AiFailure code. Every
 * request is kept, so tests can check what would have been sent. No provider is contacted.
 */
final class FakeModelGateway implements ModelGateway {

	/**
	 * Requests received.
	 *
	 * @var list<ModelRequest>
	 */
	public array $requests = array();

	/**
	 * Constructor.
	 *
	 * @param list<array{reply?: string, failure?: string}> $script Steps, used in order.
	 */
	public function __construct( private array $script ) {
	}

	/**
	 * Sends a request and returns the reply.
	 *
	 * @param ModelRequest $request Request.
	 * @throws LogicException When the script has no step left. A failure step raises AiFailure.
	 */
	public function generate( ModelRequest $request ): ModelReply {
		$this->requests[] = $request;
		$step             = array_shift( $this->script );
		if ( null === $step ) {
			throw new LogicException( 'fake_gateway_script_empty' );
		}

		if ( isset( $step['failure'] ) ) {
			AiFailure::raise( $step['failure'] );
		}

		return new ModelReply( $step['reply'] ?? '', 'fake', 'Fake provider', 'fake-model-1', 100, 50 );
	}

	/**
	 * A reply in the proposal format.
	 *
	 * @param string   $candidate   Candidate JSON text.
	 * @param string[] $assumptions Assumptions.
	 * @param string[] $unresolved  Unresolved notes.
	 */
	public static function reply( string $candidate, array $assumptions = array(), array $unresolved = array() ): string {
		return (string) wp_json_encode(
			array(
				'candidate_json' => $candidate,
				'assumptions'    => $assumptions,
				'unresolved'     => $unresolved,
			)
		);
	}
}
