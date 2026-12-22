<?php
/**
 * Classic ([woocommerce_checkout]) checkout integration: the service point picker + order meta.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

use Zippendo\WooCommerce\Orders\OrderMeta;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the shared service point picker into the CLASSIC checkout (the `[woocommerce_checkout]`
 * shortcode). The Blocks checkout mounts the same picker from its inner block; both funnel through the
 * shared {@see OrderMeta::write()} so the stored contract is identical.
 *
 * Flow:
 * 1. {@see render_service_point_container()} on `woocommerce_after_shipping_rate` prints the empty
 *    `#zippendo-service-point` container beneath the chosen Zippendo service-point rate, carrying the
 *    rate and the shipping destination the store checks a point against. This hook fires both on the
 *    initial checkout render AND inside the `update_order_review` AJAX re-render (which defines
 *    `WOOCOMMERCE_CHECKOUT`, so `is_checkout()` is true in both), which is what lets the container
 *    appear the moment the shopper selects the pickup rate.
 * 2. `build/classic-service-point.js` (from `client/classic/`, enqueued by {@see maybe_enqueue_assets()}
 *    on top of the picker bundle) moves the picker into that container after every re-render; the
 *    picker searches through the `zippendo/v1/service-points` REST route and stores the chosen point
 *    through `POST /zippendo/v1/service-point` (`DELETE` to forget it).
 * 3. {@see validate_selection()} on `woocommerce_after_checkout_validation` blocks order placement
 *    when a service-point rate is chosen without a valid, rate-matching selection.
 * 4. {@see write_order_meta()} on `woocommerce_checkout_create_order` stamps the canonical meta, and
 *    {@see clear_selection()} on `woocommerce_checkout_order_processed` clears the session selection.
 */
final class ClassicCheckout {

	/**
	 * Shipping-rate meta flag marking a rate as a service-point (pickup) rate.
	 *
	 * @var string
	 */
	private const RATE_META_IS_SERVICE_POINT = 'zippendo_is_service_point';

	/**
	 * Shipping-rate meta carrying the bare Zippendo rate id.
	 *
	 * @var string
	 */
	private const RATE_META_RATE_ID = 'zippendo_rate_id';

	/**
	 * Script handle for the built classic-checkout entry.
	 *
	 * @var string
	 */
	public const SCRIPT_HANDLE = 'zippendo-classic-service-point';

	/**
	 * Build path (relative to the plugin root) of the entry and its generated asset manifest.
	 */
	private const BUILD_SCRIPT = 'build/classic-service-point.js';
	private const BUILD_ASSET  = 'build/classic-service-point.asset.php';

	/**
	 * The global the entry reads its settings from.
	 *
	 * @var string
	 */
	private const CONFIG_GLOBAL = 'zippendoClassicCheckout';

	/**
	 * Session store for the chosen point. Injectable for tests.
	 *
	 * @var SessionStore
	 */
	private SessionStore $session_store;

	/**
	 * Canonical order-meta writer. Injectable for tests.
	 *
	 * @var OrderMeta
	 */
	private OrderMeta $order_meta;

	/**
	 * Shared service point service, for the destination a point is checked against.
	 *
	 * @var ServicePointSelection
	 */
	private ServicePointSelection $selection;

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
	 * @param SessionStore|null $session_store Optional store override (tests).
	 * @param OrderMeta|null    $order_meta    Optional writer override (tests).
	 * @param string|null       $plugin_path   Plugin root path (defaults to `ZIPPENDO_WC_PATH`).
	 * @param string|null       $plugin_url    Plugin root URL (defaults to `ZIPPENDO_WC_URL`).
	 */
	public function __construct( ?SessionStore $session_store = null, ?OrderMeta $order_meta = null, ?string $plugin_path = null, ?string $plugin_url = null ) {
		$this->session_store = $session_store ?? new SessionStore();
		$this->order_meta    = $order_meta ?? new OrderMeta( $this->session_store );
		$this->selection     = new ServicePointSelection( null, $this->session_store );
		$this->plugin_path   = $plugin_path ?? ( defined( 'ZIPPENDO_WC_PATH' ) ? (string) ZIPPENDO_WC_PATH : '' );
		$this->plugin_url    = $plugin_url ?? ( defined( 'ZIPPENDO_WC_URL' ) ? (string) ZIPPENDO_WC_URL : '' );
	}

	/**
	 * Wire up the classic-checkout hooks. Call once from the plugin bootstrap.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_after_shipping_rate', array( $this, 'render_service_point_container' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_selection' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'write_order_meta' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'clear_selection' ) );
	}

	/**
	 * Print the picker's container beneath a chosen Zippendo service-point rate.
	 *
	 * @param mixed $method A `WC_Shipping_Rate` (validated defensively).
	 * @param mixed $index  The package index this rate belongs to.
	 * @return void
	 */
	public function render_service_point_container( $method, $index ): void {
		if ( function_exists( 'is_checkout' ) && ! is_checkout() ) {
			return;
		}

		if ( ! is_object( $method ) || ! is_callable( array( $method, 'get_method_id' ) ) || ! is_callable( array( $method, 'get_meta_data' ) ) || ! is_callable( array( $method, 'get_id' ) ) ) {
			return;
		}

		if ( 'zippendo' !== (string) $method->get_method_id() ) {
			return;
		}

		$meta = $method->get_meta_data();
		if ( ! is_array( $meta ) || 'yes' !== (string) ( $meta[ self::RATE_META_IS_SERVICE_POINT ] ?? '' ) ) {
			return;
		}

		// Only for the CURRENTLY-chosen method of this package — never beneath an unselected rate.
		if ( ! $this->is_chosen_method( (string) $method->get_id(), $index ) ) {
			return;
		}

		$bare_rate_id = OrderMeta::bare_rate_id( (string) ( $meta[ self::RATE_META_RATE_ID ] ?? '' ) );
		if ( '' === $bare_rate_id ) {
			return;
		}

		$label       = is_callable( array( $method, 'get_label' ) ) ? (string) $method->get_label() : '';
		$destination = $this->selection->destination();

		printf(
			'<div id="zippendo-service-point" class="zippendo-service-point" data-rate-id="%1$s" data-rate-label="%2$s" data-country="%3$s" data-postcode="%4$s"></div>',
			esc_attr( $bare_rate_id ),
			esc_attr( $label ),
			esc_attr( $destination['countryCode'] ),
			esc_attr( $destination['postalCode'] )
		);
	}

	/**
	 * Enqueue the picker bundle, its stylesheet and the classic entry with its settings — on the
	 * classic checkout page only (a page holding the checkout block mounts the picker from the block).
	 * `is_checkout()` is also true on the order-received and order-pay pages, where no rate is chosen.
	 *
	 * @return void
	 */
	public function maybe_enqueue_assets(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) ) {
			return;
		}
		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			return;
		}

		$asset = BuildAsset::read( $this->plugin_path . self::BUILD_ASSET );

		PickerAssets::register( $this->plugin_url );
		wp_enqueue_style( PickerAssets::HANDLE );
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->plugin_url . self::BUILD_SCRIPT,
			array_merge( $asset['dependencies'], array( PickerAssets::HANDLE ) ),
			$asset['version'],
			true
		);

		$config              = PickerAssets::script_config( $this->plugin_url );
		$config['selection'] = $this->localized_selection();
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			// `wp_localize_script()` would turn the numbers into strings; JSON_HEX_TAG keeps a point name from closing the tag.
			sprintf( 'window.%s = %s;', self::CONFIG_GLOBAL, wp_json_encode( $config, JSON_HEX_TAG ) ),
			'before'
		);
	}

	/**
	 * Block checkout when a service-point rate is chosen without a valid, matching selection.
	 *
	 * @param mixed $data   Posted checkout data (unused; part of the hook signature).
	 * @param mixed $errors A `WP_Error` accumulator.
	 * @return void
	 */
	public function validate_selection( $data, $errors ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $data is part of the woocommerce_after_checkout_validation signature.
		$chosen_bare_rate_id = ServicePointSelection::chosen_service_point_rate_id();
		$selection           = $this->session_store->get_selected_point();

		if ( ! self::selection_is_invalid( $chosen_bare_rate_id, $selection ) ) {
			return;
		}

		if ( is_object( $errors ) && is_callable( array( $errors, 'add' ) ) ) {
			$errors->add(
				'zippendo_service_point',
				__( 'Please choose a service point for your delivery.', 'zippendo-for-woocommerce' )
			);
		}
	}

	/**
	 * Stamp the canonical Zippendo meta onto the order being created.
	 *
	 * @param mixed $order The order (`WC_Order`).
	 * @param mixed $data  Posted checkout data (unused; part of the hook signature).
	 * @return void
	 */
	public function write_order_meta( $order, $data = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $data is part of the woocommerce_checkout_create_order signature.
		if ( $order instanceof \WC_Order ) {
			$this->order_meta->write( $order );
		}
	}

	/**
	 * Clear the stored selection once the order has been processed.
	 *
	 * @return void
	 */
	public function clear_selection(): void {
		$this->session_store->clear();
	}

	/**
	 * The pure validation core: whether the chosen service-point rate lacks a valid, matching
	 * selection. Delegates to the shared {@see ServicePointSelection::selection_is_invalid()} so the
	 * classic and Blocks checkouts share ONE matrix; kept here as the classic checkout's stable entry
	 * point (see the validation matrix on the shared service for the full contract).
	 *
	 * @param string|null                                                   $chosen_bare_rate_id Bare rate id of the chosen SP rate, or null.
	 * @param array{point?: array, rateId?: string, postcode?: string}|null $selection           The stored selection, or null.
	 * @return bool
	 */
	public static function selection_is_invalid( ?string $chosen_bare_rate_id, ?array $selection ): bool {
		return ServicePointSelection::selection_is_invalid( $chosen_bare_rate_id, $selection );
	}

	/**
	 * Whether a rate id is the currently-chosen shipping method for a package index.
	 *
	 * @param string $rate_id The full WC rate id.
	 * @param mixed  $index   The package index.
	 * @return bool
	 */
	private function is_chosen_method( string $rate_id, $index ): bool {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}

		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return false;
		}

		$chosen = $wc->session->get( 'chosen_shipping_methods' );
		if ( ! is_array( $chosen ) ) {
			return false;
		}

		return isset( $chosen[ $index ] ) && $rate_id === (string) $chosen[ $index ];
	}

	/**
	 * The current stored selection, shaped for the picker's first render, or null.
	 *
	 * @return array{rateId: string, point: array<string, mixed>}|null
	 */
	private function localized_selection(): ?array {
		$selection = $this->session_store->get_selected_point();
		if ( null === $selection ) {
			return null;
		}

		return array(
			'rateId' => $selection['rateId'],
			'point'  => $selection['point'],
		);
	}
}
