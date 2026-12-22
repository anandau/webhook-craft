<?php
/**
 * The list-transformers tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/list-transformers`: a summary of each transformer, optionally only those that
 * accept a value type or belong to a category. `get-transformer-schema` gives the options.
 */
final class ListTransformers extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'list-transformers';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'List Webhook Craft transformers', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Lists the transformers a Webhook Craft field can pass through, such as text.trim or phone.normalize, with the value types each accepts and returns. Optionally only those accepting one type or in one category. Reads the catalog only.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'type'     => Schemas::id( __( 'Only transformers that accept this value type, such as string or decimal.', 'webhook-craft' ) ),
				'category' => Schemas::id( __( 'Only transformers in this category.', 'webhook-craft' ) ),
			)
		);
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output( array( 'transformers' => Schemas::objects() ) );
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>
	 */
	public function execute( array $input, RestServices $services ): array {
		$type     = is_string( $input['type'] ?? null ) ? $input['type'] : null;
		$category = is_string( $input['category'] ?? null ) ? $input['category'] : null;

		$list = array();
		foreach ( $services->catalog->to_array()['transformers'] as $transformer ) {
			$accepted = is_array( $transformer['accepted_types'] ?? null ) ? $transformer['accepted_types'] : array();
			if ( ( null !== $type && ! in_array( $type, $accepted, true ) ) || ( null !== $category && ( $transformer['category'] ?? null ) !== $category ) ) {
				continue;
			}

			$list[] = array(
				'id'             => $transformer['id'] ?? '',
				'label'          => $transformer['label'] ?? '',
				'description'    => $transformer['description'] ?? '',
				'category'       => $transformer['category'] ?? '',
				'accepted_types' => $accepted,
				'output_types'   => $transformer['output_types'] ?? array(),
				'version'        => $transformer['version'] ?? '',
			);
		}

		return array( 'transformers' => $list );
	}
}
