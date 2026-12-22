<?php
/**
 * WooCommerce Blocks integration: registers the service point inner-block frontend script.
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
 * The frontend bundle (built by `@wordpress/scripts` into `build/blocks-checkout.js`, with a
 * `*.asset.php` carrying its extracted dependency handles + content hash) registers a forced inner
 * block under `woocommerce/checkout-shipping-methods-block` that mounts the shared service point picker
 * ({@see PickerAssets}, a script dependency; its stylesheet is enqueued with the checkout block). The
 * `wc-blocks-checkout` handle in the asset deps is what makes `window.wc.blocksCheckout` available to it
 * (and satisfies WC 10.9's `DependencyDetection` global-usage guard).
 */
final class BlocksIntegration implements IntegrationInterface {

	/**
	 * Script handle for the built inner-block frontend bundle.
	 *
	 * @var string
	 */
	public const SCRIPT_HANDLE = 'zippendo-service-point-block';

	/**
	 * Build path (relative to the plugin root) of the bundle and its generated asset manifest. Up to
	 * 0.2.0 the bundle was `build/blocks-service-point.js`, which lists the points the cart extension
	 * sent; the extension no longer sends them, so a cache that ignores `?ver=` must never answer the
	 * new store with that file.
	 */
	private const BUILD_SCRIPT = 'build/blocks-checkout.js';
	private const BUILD_ASSET  = 'build/blocks-checkout.asset.php';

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
	 * `cartData.extensions.<name>` namespace ({@see StoreApi::EXTENSION_NAMESPACE}).
	 *
	 * @return string
	 */
	public function get_name() {
		return StoreApi::EXTENSION_NAMESPACE;
	}

	/**
	 * Register (not enqueue) the built frontend script on top of the picker bundle. The Blocks
	 * IntegrationRegistry enqueues the handle for us as part of the checkout block's scripts; it calls
	 * this on every request, so the picker's stylesheet waits for the checkout block itself.
	 *
	 * @return void
	 */
	public function initialize() {
		$asset = BuildAsset::read( $this->plugin_path . self::BUILD_ASSET );

		PickerAssets::register( $this->plugin_url );
		wp_register_script(
			self::SCRIPT_HANDLE,
			$this->plugin_url . self::BUILD_SCRIPT,
			array_merge( $asset['dependencies'], array( PickerAssets::HANDLE ) ),
			$asset['version'],
			true
		);

		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', array( $this, 'enqueue_style' ) );
	}

	/**
	 * Enqueue the picker's stylesheet with the checkout block.
	 *
	 * @return void
	 */
	public function enqueue_style(): void {
		wp_enqueue_style( PickerAssets::HANDLE );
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
	 * The picker's settings, for the block on the client (`getSetting('zippendo_data')`). The stored
	 * point comes from the live `cartData.extensions.zippendo` instead, which refreshes per cart fetch.
	 *
	 * @return array<string, mixed>
	 */
	public function get_script_data() {
		return PickerAssets::script_config( $this->plugin_url );
	}
}
