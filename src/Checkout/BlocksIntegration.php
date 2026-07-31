<?php
/**
 * WooCommerce Blocks integration: registers the pickup-point inner-block frontend script.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the built `zippendo/service-point` inner-block frontend bundle with the WooCommerce Blocks
 * checkout, via the real {@see IntegrationInterface} (verified FQN
 * `Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface` in WC 10.9's `src/Blocks/Integrations`).
 *
 * The instance is handed to the IntegrationRegistry on `woocommerce_blocks_checkout_block_registration`
 * (the registry's identifier is the block name + `_block` — verified in
 * `src/Blocks/BlockTypes/AbstractBlock.php` → `woocommerce_blocks_checkout_block_registration`). The
 * registry then enqueues our {@see get_script_handles()} alongside the checkout block's own scripts and
 * calls {@see initialize()} once.
 *
 * The frontend bundle (built by `@wordpress/scripts` into `build/blocks-service-point.js`, with a
 * `*.asset.php` carrying its extracted dependency handles + content hash) registers a forced inner
 * block under `woocommerce/checkout-shipping-methods-block`. The `wc-blocks-checkout` handle in the
 * asset deps is what makes `window.wc.blocksCheckout` available to it (and satisfies WC 10.9's
 * `DependencyDetection` global-usage guard).
 */
final class BlocksIntegration implements IntegrationInterface {

	/**
	 * Script handle for the built inner-block frontend bundle.
	 *
	 * @var string
	 */
	public const SCRIPT_HANDLE = 'zippendo-service-point-block';

	/**
	 * Build path (relative to the plugin root) of the bundle and its generated asset manifest.
	 */
	private const BUILD_SCRIPT = 'build/blocks-service-point.js';
	private const BUILD_ASSET  = 'build/blocks-service-point.asset.php';
	// `@wordpress/scripts` emits extracted styles with a `style-` prefix (`style-<entry>.css`).
	private const BUILD_STYLE = 'build/style-blocks-service-point.css';

	/**
	 * Plugin root filesystem path (with trailing slash). Injectable for tests.
	 *
	 * @var string
	 */
	private string $plugin_path;

	/**
	 * Plugin root URL (with trailing slash). Injectable for tests.
	 *
	 * @var string
	 */
	private string $plugin_url;

	/**
	 * Constructor.
	 *
	 * @param string|null $plugin_path Plugin root path (defaults to `ZIPPENDO_WC_PATH`).
	 * @param string|null $plugin_url  Plugin root URL (defaults to `ZIPPENDO_WC_URL`).
	 */
	public function __construct( ?string $plugin_path = null, ?string $plugin_url = null ) {
		$this->plugin_path = $plugin_path ?? ( defined( 'ZIPPENDO_WC_PATH' ) ? (string) ZIPPENDO_WC_PATH : '' );
		$this->plugin_url  = $plugin_url ?? ( defined( 'ZIPPENDO_WC_URL' ) ? (string) ZIPPENDO_WC_URL : '' );
	}

	/**
	 * The integration name — the key WooCommerce Blocks tracks this integration under, and the
	 * `cartData.extensions.<name>` namespace ({@see StoreApi::NAMESPACE}).
	 *
	 * @return string
	 */
	public function get_name() {
		return StoreApi::NAMESPACE;
	}

	/**
	 * Register (not enqueue) the built frontend script + its translations + optional style. The Blocks
	 * IntegrationRegistry enqueues the handle for us as part of the checkout block's scripts.
	 *
	 * @return void
	 */
	public function initialize() {
		$asset = $this->asset_data();

		wp_register_script(
			self::SCRIPT_HANDLE,
			$this->plugin_url . self::BUILD_SCRIPT,
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( self::SCRIPT_HANDLE, 'zippendo-for-woocommerce', $this->plugin_path . 'languages' );

		if ( file_exists( $this->plugin_path . self::BUILD_STYLE ) ) {
			wp_register_style(
				self::SCRIPT_HANDLE,
				$this->plugin_url . self::BUILD_STYLE,
				array(),
				$asset['version']
			);
		}
	}

	/**
	 * Script handles to enqueue in the frontend checkout context.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( self::SCRIPT_HANDLE );
	}

	/**
	 * Script handles to enqueue in the editor context. The block is force-rendered on the frontend
	 * only (never inserted/removed in the editor), so there is no editor script.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array();
	}

	/**
	 * Small, non-secret initial data made available to the block on the client
	 * (`getSetting('zippendo_data')`): the current stored selection, if any. The block primarily reads
	 * the live `cartData.extensions.zippendo` (which refreshes per cart fetch); this is a static seed.
	 *
	 * @return array<string, mixed>
	 */
	public function get_script_data() {
		$selection = ( new SessionStore() )->get_selected_point();

		return array(
			'selectedServicePoint' => ( is_array( $selection ) && isset( $selection['point'] ) && is_array( $selection['point'] ) ) ? $selection['point'] : null,
		);
	}

	/**
	 * Read the generated `*.asset.php` (dependency handles + content-hash version). Falls back to no
	 * dependencies + the plugin version when the build manifest is missing.
	 *
	 * @return array{dependencies: string[], version: string}
	 */
	private function asset_data(): array {
		$asset_path = $this->plugin_path . self::BUILD_ASSET;

		if ( is_readable( $asset_path ) ) {
			$asset = include $asset_path;
			if ( is_array( $asset ) && isset( $asset['dependencies'], $asset['version'] ) && is_array( $asset['dependencies'] ) ) {
				return array(
					'dependencies' => array_map( 'strval', $asset['dependencies'] ),
					'version'      => (string) $asset['version'],
				);
			}
		}

		return array(
			'dependencies' => array(),
			'version'      => defined( 'ZIPPENDO_WC_VERSION' ) ? (string) ZIPPENDO_WC_VERSION : '',
		);
	}
}
