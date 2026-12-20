<?php
/**
 * The catalog route.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use WP_REST_Response;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * `GET /catalog`: the definitions a client builds flows from (ARCHITECTURE.md §13, §21.1).
 */
final class CatalogController {

	/**
	 * Constructor.
	 *
	 * @param RestServices $services Services.
	 */
	public function __construct( private readonly RestServices $services ) {
	}

	/**
	 * The catalog.
	 */
	public function get(): WP_REST_Response {
		return new WP_REST_Response(
			array_merge(
				$this->services->catalog->to_array(),
				array(
					'schema_version'       => FlowSchema::CURRENT_VERSION,
					'methods'              => FlowSchema::METHODS,
					'authentication_types' => FlowSchema::AUTHENTICATION_TYPES,
					'limits'               => array(
						'max_attempts'     => FlowSchema::MAX_ATTEMPTS,
						'default_attempts' => FlowSchema::DEFAULT_ATTEMPTS,
						'min_timeout'      => FlowSchema::MIN_TIMEOUT_SECONDS,
						'max_timeout'      => FlowSchema::MAX_TIMEOUT_SECONDS,
						'default_timeout'  => FlowSchema::DEFAULT_TIMEOUT_SECONDS,
						'max_nodes'        => FlowSchema::MAX_NODES,
						'max_depth'        => FlowSchema::MAX_DEPTH,
						'max_transforms'   => FlowSchema::MAX_TRANSFORMS_PER_NODE,
						'max_headers'      => FlowSchema::MAX_HEADERS,
						'max_config_bytes' => FlowSchema::MAX_CONFIG_BYTES,
					),
					'samples'              => $this->services->samples,
					'unavailable_triggers' => $this->services->catalog->unavailable_triggers(),
				)
			)
		);
	}
}
