<?php
/**
 * Read-only system status snapshot.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Admin;

use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyReadiness;

/**
 * Collects a small, non-secret status snapshot for the admin health screen.
 *
 * Optional platform features (WooCommerce, Abilities API, AI Client) are feature-detected
 * only; nothing is called or required. The master key is reported as a status, never as a
 * value. No URL, user data or credential is included.
 */
final class SystemStatus {

	/**
	 * Constructor.
	 *
	 * @param string $plugin_version Plugin version.
	 * @param string $schema_status  Database schema status from the migrator.
	 * @param string $outbound       `allowed`, or the send gate's stable reason for holding
	 *                               deliveries (ADR-0018).
	 */
	public function __construct( private readonly string $plugin_version, private readonly string $schema_status, private readonly string $outbound = 'unknown' ) {
	}

	/**
	 * Snapshot for the admin boot data.
	 *
	 * @return array<string, string|bool|null>
	 */
	public function snapshot(): array {
		return array(
			'pluginVersion'      => $this->plugin_version,
			'phpVersion'         => PHP_VERSION,
			'wordpressVersion'   => (string) get_bloginfo( 'version' ),
			'environmentType'    => wp_get_environment_type(),
			'multisite'          => is_multisite(),
			'woocommerceVersion' => defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : null,
			'abilitiesApi'       => function_exists( 'wp_register_ability' ),
			'aiClient'           => function_exists( 'wp_ai_client_prompt' ),
			'sodium'             => function_exists( 'sodium_crypto_secretbox' ),
			'masterKey'          => MasterKeyReadiness::evaluate( MasterKeyReadiness::configured_value() ),
			'databaseSchema'     => $this->schema_status,
			'outboundDelivery'   => $this->outbound,
		);
	}
}
