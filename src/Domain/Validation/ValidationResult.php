<?php
/**
 * Validation result.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Validation;

/**
 * Ordered, bounded list of validation errors. Valid when the list is empty.
 */
final class ValidationResult {

	/**
	 * Errors in deterministic traversal order.
	 *
	 * @var list<ValidationError>
	 */
	private readonly array $errors;

	/**
	 * Constructor.
	 *
	 * @param array $errors Errors.
	 *
	 * @phpstan-param list<ValidationError> $errors
	 */
	public function __construct( array $errors ) {
		$this->errors = $errors;
	}

	/**
	 * Whether there are no errors.
	 */
	public function is_valid(): bool {
		return array() === $this->errors;
	}

	/**
	 * Errors.
	 *
	 * @return list<ValidationError>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Error codes, in order.
	 *
	 * @return list<string>
	 */
	public function codes(): array {
		$codes = array();
		foreach ( $this->errors as $error ) {
			$codes[] = $error->code;
		}

		return $codes;
	}

	/**
	 * Whether an error with this code exists, optionally at this pointer.
	 *
	 * @param string      $code    Code.
	 * @param string|null $pointer Pointer, or null for any location.
	 */
	public function has( string $code, ?string $pointer = null ): bool {
		foreach ( $this->errors as $error ) {
			if ( $error->code === $code && ( null === $pointer || $error->pointer === $pointer ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Safe array projection.
	 *
	 * @return list<array{code: string, pointer: string, offset?: int}>
	 */
	public function to_array(): array {
		$data = array();
		foreach ( $this->errors as $error ) {
			$data[] = $error->to_array();
		}

		return $data;
	}
}
