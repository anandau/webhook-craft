<?php
/**
 * Shared JSON Schema pieces of the agent tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities;

use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * JSON Schema fragments for ability inputs and outputs. Definitions and values travel as JSON
 * text, never as decoded arrays, so number literals, `{}` versus `[]` and null stay exact
 * (ADR-0019, ADR-0029).
 */
final class Schemas {

	/**
	 * Longest stable ID accepted.
	 */
	public const MAX_ID = 100;

	/**
	 * An object input with these properties and no others.
	 *
	 * @param array<string, array<string, mixed>> $properties Properties.
	 * @param string[]                            $required   Required properties, in order.
	 * @return array<string, mixed>
	 */
	public static function input( array $properties, array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);

		if ( array() === $required ) {
			// No input is the same as an empty object.
			$schema['default'] = array();
		} else {
			$schema['required'] = $required;
		}

		return $schema;
	}

	/**
	 * A stable ID.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	public static function id( string $description ): array {
		return array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => self::MAX_ID,
			'description' => $description,
		);
	}

	/**
	 * JSON text of a flow definition or a value.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	public static function json_text( string $description ): array {
		return array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => FlowSchema::MAX_CONFIG_INPUT_BYTES,
			'description' => $description,
		);
	}

	/**
	 * A list of objects.
	 *
	 * @return array<string, mixed>
	 */
	public static function objects(): array {
		return array(
			'type'  => 'array',
			'items' => array( 'type' => 'object' ),
		);
	}

	/**
	 * Safe errors `{code, pointer, offset?}`.
	 *
	 * @return array<string, mixed>
	 */
	public static function errors(): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'required'   => array( 'code', 'pointer' ),
				'properties' => array(
					'code'    => array( 'type' => 'string' ),
					'pointer' => array( 'type' => 'string' ),
					'offset'  => array( 'type' => 'integer' ),
				),
			),
		);
	}

	/**
	 * Evaluation trace entries; they hold no raw personal value (ADR-0014).
	 *
	 * @return array<string, mixed>
	 */
	public static function trace(): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'required'   => array( 'pointer', 'step', 'attributes' ),
				'properties' => array(
					'pointer'    => array( 'type' => 'string' ),
					'step'       => array( 'type' => 'string' ),
					'attributes' => array( 'type' => 'object' ),
				),
			),
		);
	}

	/**
	 * An object output with these required properties.
	 *
	 * @param array<string, array<string, mixed>> $properties Properties, all required.
	 * @return array<string, mixed>
	 */
	public static function output( array $properties ): array {
		return array(
			'type'       => 'object',
			'required'   => array_keys( $properties ),
			'properties' => $properties,
		);
	}
}
