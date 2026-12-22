<?php
/**
 * Core plugin bootstrap.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce;

use Zippendo\WooCommerce\Checkout\BlocksIntegration;
use Zippendo\WooCommerce\Checkout\ClassicCheckout;
use Zippendo\WooCommerce\Checkout\PickerAssets;
use Zippendo\WooCommerce\Checkout\StoreApi;
use Zippendo\WooCommerce\Orders\AdminDisplay;
use Zippendo\WooCommerce\Rest\CheckoutController;
use Zippendo\WooCommerce\Shipping\ShippingMethod;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin controller.
 *
 * Boots the integration once WooCommerce is confirmed active and owns the hook
 * wiring that later phases (checkout rates, pickup points, order sync) extend.
 */
final class Plugin {

	/**
	 * Shared singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Retrieve the shared instance, booting the plugin on first access.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	/**
	 * Private constructor enforces the singleton.
	 */
	private function __construct() {}

	/**
	 * Boot the plugin: guard on WooCommerce, then wire up hooks.
	 *
	 * @return void
	 */
	private function boot(): void {
		if ( ! $this->is_woocommerce_active() ) {
			add_action( 'admin_notices', array( $this, 'render_missing_woocommerce_notice' ) );

			return;
		}

		$this->register_hooks();
	}

	/**
	 * Whether WooCommerce is loaded.
	 *
	 * @return bool
	 */
	private function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Register the plugin's WordPress and WooCommerce hooks.
	 *
	 * Wires the settings screen, the checkout REST routes (admin connection-check + the public
	 * service point search and choice the picker calls), the Zippendo shipping method (so it can be
	 * attached to shipping zones and rate the cart at checkout), the shared service point picker on the
	 * classic checkout + order-meta writer, the picker on the Blocks checkout (Store API + inner-block
	 * integration), and the admin/email/thank-you service point display.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		( new Settings() )->register();

		add_filter( 'woocommerce_shipping_methods', array( $this, 'register_shipping_method' ) );

		add_action(
			'rest_api_init',
			static function (): void {
				( new CheckoutController() )->register_routes();
			}
		);

		( new ClassicCheckout() )->register();
		PickerAssets::register_nonce_refresh();
		( new AdminDisplay() )->register();

		// Blocks checkout: register the Store API extension/callback/order hooks once the Store API is
		// available, and hand the inner-block integration to the checkout block's IntegrationRegistry.
		//
		// `woocommerce_blocks_loaded` fires from WooCommerce's own boot (WC loads before this plugin
		// alphabetically), so by the time this `plugins_loaded` callback runs the action has usually
		// ALREADY fired — a plain `add_action()` would silently never run. Register immediately when it
		// has fired, else hook it (covers both orderings). See WC's Blocks Bootstrap docblock, which
		// warns that same-priority `plugins_loaded` ordering is unpredictable.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			( new StoreApi() )->register();
		} else {
			add_action(
				'woocommerce_blocks_loaded',
				static function (): void {
					( new StoreApi() )->register();
				}
			);
		}

		add_action(
			'woocommerce_blocks_checkout_block_registration',
			static function ( $integration_registry ): void {
				if ( is_object( $integration_registry ) && is_callable( array( $integration_registry, 'register' ) ) ) {
					$integration_registry->register( new BlocksIntegration() );
				}
			}
		);
	}

	/**
	 * Register the Zippendo shipping method with WooCommerce.
	 *
	 * WooCommerce's `woocommerce_shipping_methods` filter expects a `method_id => class-name` map; it
	 * instantiates the class itself (`new $class( $instance_id )`) when the method is loaded globally
	 * (instance 0) and, crucially, once per zone instance it is attached to. Registering the class name
	 * here is what makes the method (a) selectable in the zones UI and (b) rated at checkout.
	 *
	 * @param array $methods Existing `method_id => class-name` map.
	 * @return array
	 */
	public function register_shipping_method( array $methods ): array {
		$methods[ ShippingMethod::METHOD_ID ] = ShippingMethod::class;

		return $methods;
	}

	/**
	 * Render an admin notice when WooCommerce is missing.
	 *
	 * @return void
	 */
	public function render_missing_woocommerce_notice(): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__(
				'Zippendo for WooCommerce requires WooCommerce to be installed and active.',
				'zippendo-for-woocommerce'
			)
		);
	}
}
