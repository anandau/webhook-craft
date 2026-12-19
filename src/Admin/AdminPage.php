<?php
/**
 * Admin page and assets.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Admin;

use WPVibes\WebhookCraft\Rest\Routes;

/**
 * Registers the single Webhook Craft admin screen and enqueues the React bundle on that
 * screen only (ARCHITECTURE.md §2.1, §5). Script dependencies and version come from the
 * generated assets/build/index.asset.php manifest.
 *
 * - The screen is open to a user with any of the plugin's screen capabilities (flows,
 *   settings, delivery logs, credentials); each REST route checks its own capability again,
 *   so the screen only decides which of its sections it offers.
 * - The boot data holds the REST root, the REST nonce (which is never an authorization on
 *   its own) and the user's plugin capabilities. The status snapshot is included only for
 *   users who manage settings.
 */
final class AdminPage {

	public const MENU_SLUG     = 'webhook-craft';
	public const SCRIPT_HANDLE = 'webhook-craft-admin';
	public const ROOT_ID       = 'webhook-craft-admin-root';
	public const STYLE_HANDLE  = 'webhook-craft-admin';

	/**
	 * Capabilities that open the screen, in the order the menu checks them.
	 */
	private const SCREEN_CAPABILITIES = array( Capabilities::MANAGE_FLOWS, Capabilities::MANAGE_SETTINGS, Capabilities::VIEW_LOGS, Capabilities::MANAGE_CREDENTIALS );

	/**
	 * Hook suffix returned by add_menu_page(), or null before registration.
	 *
	 * @var string|null
	 */
	private ?string $hook_suffix = null;

	/**
	 * Constructor.
	 *
	 * @param string       $plugin_file Absolute path of the main plugin file.
	 * @param SystemStatus $status      Status snapshot provider.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly SystemStatus $status
	) {
	}

	/**
	 * Hooks into WordPress admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the top-level menu.
	 */
	public function add_menu(): void {
		$suffix = add_menu_page(
			__( 'Webhook Craft', 'webhook-craft' ),
			__( 'Webhook Craft', 'webhook-craft' ),
			self::menu_capability(),
			self::MENU_SLUG,
			array( $this, 'render' ),
			'dashicons-randomize'
		);

		$this->hook_suffix = '' !== $suffix ? $suffix : null;
	}

	/**
	 * Renders the React mount point, or a notice when assets are not built.
	 */
	public function render(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'webhook-craft' ), 403 );
		}

		if ( null === $this->asset_manifest() ) {
			printf(
				'<div class="wrap"><h1>%1$s</h1><div class="notice notice-error"><p>%2$s</p></div></div>',
				esc_html__( 'Webhook Craft', 'webhook-craft' ),
				esc_html__( 'Admin assets are missing. Install a release build or run "npm run build".', 'webhook-craft' )
			);
			return;
		}

		printf( '<div class="wrap" id="%s"></div>', esc_attr( self::ROOT_ID ) );
	}

	/**
	 * Enqueues the admin bundle on the plugin screen only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( null === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		if ( ! self::allowed() ) {
			return;
		}

		$manifest = $this->asset_manifest();
		if ( null === $manifest ) {
			return;
		}

		$script_url = plugins_url( 'assets/build/index.js', $this->plugin_file );
		if ( '' === $script_url ) {
			return;
		}

		wp_register_script(
			self::SCRIPT_HANDLE,
			$script_url,
			$manifest['dependencies'],
			$manifest['version'],
			array( 'in_footer' => true )
		);

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.webhookCraftBoot = ' . wp_json_encode( $this->boot(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
			'before'
		);

		wp_set_script_translations( self::SCRIPT_HANDLE, 'webhook-craft' );
		wp_enqueue_script( self::SCRIPT_HANDLE );

		// The bundle's styles (its own and DataViews', ADR-0022 §3) load after wp-components.
		$style = dirname( $this->plugin_file ) . '/assets/build/style-index.css';
		if ( is_readable( $style ) ) {
			wp_enqueue_style( self::STYLE_HANDLE, plugins_url( 'assets/build/style-index.css', $this->plugin_file ), array( 'wp-components' ), $manifest['version'] );
			wp_style_add_data( self::STYLE_HANDLE, 'rtl', 'replace' );
		} else {
			wp_enqueue_style( 'wp-components' );
		}
	}

	/**
	 * The boot data printed before the bundle.
	 *
	 * @return array<string, mixed>
	 */
	public function boot(): array {
		$capabilities = array(
			'manageFlows'       => current_user_can( Capabilities::MANAGE_FLOWS ),
			'manageCredentials' => current_user_can( Capabilities::MANAGE_CREDENTIALS ),
			'viewLogs'          => current_user_can( Capabilities::VIEW_LOGS ),
			'sendTests'         => current_user_can( Capabilities::SEND_TESTS ),
			'replay'            => current_user_can( Capabilities::REPLAY ),
			'manageSettings'    => current_user_can( Capabilities::MANAGE_SETTINGS ),
			'viewSensitive'     => current_user_can( Capabilities::VIEW_SENSITIVE ),
		);

		return array_merge(
			$capabilities['manageSettings'] ? $this->status->snapshot() : array(),
			array(
				'restRoot'     => esc_url_raw( rest_url( Routes::NAMESPACE . '/' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'adminUrl'     => esc_url_raw( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
				'capabilities' => $capabilities,
				// Times are shown in the site's timezone and the user's language (F4).
				'timeZone'     => wp_timezone_string(),
				'locale'       => get_user_locale(),
			)
		);
	}

	/**
	 * The capability the menu entry needs: the first screen capability the user holds, so
	 * the entry shows for any of them.
	 */
	public static function menu_capability(): string {
		foreach ( self::SCREEN_CAPABILITIES as $capability ) {
			if ( current_user_can( $capability ) ) {
				return $capability;
			}
		}

		return Capabilities::MANAGE_FLOWS;
	}

	/**
	 * Whether the current user may open the screen.
	 */
	private static function allowed(): bool {
		return current_user_can( self::menu_capability() );
	}

	/**
	 * Reads the generated asset manifest.
	 *
	 * @return array{dependencies: list<non-empty-string>, version: string}|null
	 */
	private function asset_manifest(): ?array {
		$path = dirname( $this->plugin_file ) . '/assets/build/index.asset.php';
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$manifest = require $path;
		if (
			! is_array( $manifest )
			|| ! isset( $manifest['dependencies'], $manifest['version'] )
			|| ! is_array( $manifest['dependencies'] )
			|| ! is_string( $manifest['version'] )
		) {
			return null;
		}

		return array(
			'dependencies' => array_values(
				array_filter(
					$manifest['dependencies'],
					static fn ( $dependency ): bool => is_string( $dependency ) && '' !== $dependency
				)
			),
			'version'      => $manifest['version'],
		);
	}
}
