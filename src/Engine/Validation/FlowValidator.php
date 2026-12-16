<?php
/**
 * Flow validator.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Validation\ValidationError;
use WPVibes\WebhookCraft\Domain\Validation\ValidationResult;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;

/**
 * Authoritative validation of complete (publishable) flow definitions (ADR-0007, ADR-0012).
 *
 * Applies every structural rule of `schema/flow-definition.v1.schema.json` plus the semantic
 * rules JSON Schema cannot express, against a frozen catalog. Returns ordered, path-addressed
 * errors with stable codes and no values. Anything not explicitly supported is rejected.
 */
final class FlowValidator {

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog of registered triggers, fields, transformers and operators.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
	}

	/**
	 * Decodes JSON text strictly, then validates it.
	 *
	 * @param string $json Flow definition JSON.
	 */
	public function validate_json( string $json ): ValidationResult {
		try {
			$definition = StrictJsonDecoder::for_configuration()->decode( $json );
		} catch ( JsonDecodeException $e ) {
			return new ValidationResult( array( new ValidationError( $e->getMessage(), '', $e->offset ) ) );
		}

		return $this->validate( $definition );
	}

	/**
	 * Validates a decoded definition.
	 *
	 * @param DataValue $definition Definition.
	 */
	public function validate( DataValue $definition ): ValidationResult {
		return ( new FlowValidationRun( $this->catalog ) )->run( $definition );
	}
}
