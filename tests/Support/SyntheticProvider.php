<?php
/**
 * Synthetic data provider for tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use Error;
use RuntimeException;
use TypeError;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * Provider serving fixed synthetic values and counting resolve calls. Absent values are
 * returned as the missing sentinel.
 */
final class SyntheticProvider implements DataProviderInterface {

	/**
	 * Resolve calls by field ID.
	 *
	 * @var array<string, int>
	 */
	public array $calls = array();

	/**
	 * Values served once each, in order, before the fixed value of a field.
	 *
	 * @var array<string, list<DataValue>>
	 */
	public array $sequence = array();

	/**
	 * Constructor.
	 *
	 * @param ProviderDefinition       $definition Definition.
	 * @param array<string, DataValue> $values     Values by field ID.
	 * @param bool                     $supported  Whether the provider supports events.
	 * @param string|null              $failure    Failure mode: `resolve_exception`, `resolve_type_error` or `supports_error`.
	 */
	public function __construct(
		private readonly ProviderDefinition $definition,
		private readonly array $values,
		private readonly bool $supported = true,
		private readonly ?string $failure = null
	) {
	}

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		return $this->definition;
	}

	/**
	 * Whether the provider supports the event.
	 *
	 * @param EventEnvelope $event Event.
	 * @throws Error When configured to fail.
	 */
	public function supports( EventEnvelope $event ): bool {
		if ( 'supports_error' === $this->failure ) {
			throw new Error( 'Fatal platform error near customer@example.com' );
		}

		return $this->supported;
	}

	/**
	 * Returns the stored value or the missing sentinel.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 * @throws RuntimeException When configured to fail.
	 * @throws TypeError When configured to fail with a type error.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$this->calls[ $field_id ] = ( $this->calls[ $field_id ] ?? 0 ) + 1;

		if ( 'resolve_exception' === $this->failure ) {
			throw new RuntimeException( 'Platform error for customer 9876543210', 0, new RuntimeException( 'secret-token-value' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double; never output.
		}

		if ( 'resolve_type_error' === $this->failure ) {
			throw new TypeError( 'Return value must be DataValue, string "9876543210" returned' );
		}

		$next = isset( $this->sequence[ $field_id ] ) ? array_shift( $this->sequence[ $field_id ] ) : null;
		if ( null !== $next ) {
			return $next;
		}

		return $this->values[ $field_id ] ?? DataValue::missing();
	}
}
