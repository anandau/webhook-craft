<?php
/**
 * WooCommerce detection.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Whether the optional WooCommerce integration can load (D55, ADR-0025). It loads only with
 * WooCommerce 9.0 or later. Otherwise the order triggers are unavailable with a stated
 * reason, and everything else keeps working.
 */
final class WooCommerceSupport {

	/**
	 * Lowest supported WooCommerce version (D55).
	 */
	public const MIN_VERSION = '9.0.0';

	/**
	 * WooCommerce is not active.
	 */
	public const MISSING = 'webhook_craft_woocommerce_missing';

	/**
	 * WooCommerce is older than MIN_VERSION.
	 */
	public const UNSUPPORTED = 'webhook_craft_woocommerce_unsupported';

	/**
	 * The trigger IDs this integration provides.
	 */
	public const TRIGGER_IDS = array(
		'wc.order.submitted',
		'wc.order.status_changed',
		'wc.order.paid',
		'wc.order.completed',
		'wc.order.cancelled',
	);

	/**
	 * The active WooCommerce version, or null when WooCommerce is not loaded.
	 */
	public static function version(): ?string {
		if ( ! defined( 'WC_VERSION' ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$version = constant( 'WC_VERSION' );

		return is_string( $version ) && '' !== $version ? $version : null;
	}

	/**
	 * Why the integration cannot load, or null when it can.
	 */
	public static function unavailable_reason(): ?string {
		$version = self::version();
		if ( null === $version ) {
			return self::MISSING;
		}

		return version_compare( $version, self::MIN_VERSION, '<' ) ? self::UNSUPPORTED : null;
	}

	/**
	 * The integration's triggers that are unavailable here, with the reason; empty when it
	 * loads.
	 *
	 * @return array<string, string>
	 */
	public static function unavailable_triggers(): array {
		$reason = self::unavailable_reason();

		return null === $reason ? array() : array_fill_keys( self::TRIGGER_IDS, $reason );
	}

	/**
	 * Declares compatibility with WooCommerce's order tables (HPOS) and the cart and checkout
	 * blocks. Both are covered by the WooCommerce integration suite in each storage mode.
	 *
	 * @param string $plugin_file Main plugin file.
	 */
	public static function declare_compatibility( string $plugin_file ): void {
		add_action(
			'before_woocommerce_init',
			static function () use ( $plugin_file ): void {
				if ( class_exists( FeaturesUtil::class ) ) {
					FeaturesUtil::declare_compatibility( 'custom_order_tables', $plugin_file, true );
					FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', $plugin_file, true );
				}
			}
		);
	}
}
