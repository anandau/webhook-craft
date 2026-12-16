<?php
/**
 * Validation error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Validation;

/**
 * One validation problem: a stable code and where it is. Never carries the offending value.
 */
final class ValidationError {

	/**
	 * Constructor.
	 *
	 * @param string   $code    Stable error code, e.g. `webhook_craft_unknown_transformer`.
	 * @param string   $pointer RFC 6901 JSON Pointer to the problem ("" for the document).
	 * @param int|null $offset  Byte offset in the source text, for decoding errors only.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $pointer,
		public readonly ?int $offset = null
	) {
	}

	/**
	 * Safe array projection.
	 *
	 * @return array{code: string, pointer: string, offset?: int}
	 */
	public function to_array(): array {
		$data = array(
			'code'    => $this->code,
			'pointer' => $this->pointer,
		);

		if ( null !== $this->offset ) {
			$data['offset'] = $this->offset;
		}

		return $data;
	}
}
