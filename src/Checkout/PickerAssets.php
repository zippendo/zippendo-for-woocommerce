<?php
/**
 * The vendored service point picker bundle and the settings both checkouts' scripts read.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

use Zippendo\WooCommerce\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the picker bundle (`assets/service-point-picker/`, built from `packages/service-point-picker`,
 * never edited here) as a script and a style the classic and block checkout scripts depend on, and builds
 * the one settings object both read: where to search, the REST nonce and where to renew it, the buyer's
 * language, the picker's texts, how long to wait for the store and where the bundle's map script is. The map
 * script is not registered: the picker loads it only once a search answer carries the merchant's map key.
 */
final class PickerAssets {

	/**
	 * Handle of the picker bundle's script and of its stylesheet.
	 *
	 * @var string
	 */
	public const HANDLE = 'zippendo-service-point-picker';

	/**
	 * The admin-ajax action that answers with a fresh `wp_rest` nonce.
	 *
	 * @var string
	 */
	public const NONCE_ACTION = 'zippendo_rest_nonce';

	/**
	 * Seconds the browser waits beyond twice the API timeout before giving up on the store.
	 *
	 * @var int
	 */
	private const TIMEOUT_MARGIN = 5;

	/**
	 * Register the bundle's script and style. Safe to call more than once.
	 *
	 * @param string $plugin_url Plugin root URL, with a trailing slash.
	 * @return void
	 */
	public static function register( string $plugin_url ): void {
		$base = self::base_url( $plugin_url );

		wp_register_script( self::HANDLE, $base . 'service-point-picker.js', array(), ZIPPENDO_WC_VERSION, true );
		wp_register_style( self::HANDLE, $base . 'service-point-picker.css', array(), ZIPPENDO_WC_VERSION );
	}

	/**
	 * Answer {@see NONCE_ACTION} for guests and signed-in buyers alike.
	 *
	 * The nonce printed with the checkout expires after 12 to 24 hours, and a checkout left open that
	 * long, or served from a page cache, would refuse every search: the Store API renews its own nonce,
	 * but not this one. The route is admin-ajax because the REST API refuses a signed-in cookie with an
	 * expired nonce and runs it as a guest without one, so it cannot renew a signed-in buyer's nonce.
	 * For a signed-in user the answer is the value core's `rest-nonce` action gives; admin-ajax sends
	 * CORS headers only to the site's own origins and `no-store`, so another site cannot read it and no
	 * shared cache keeps it. A guest's nonce is the same for every guest (user 0, no session token), so
	 * the route gives a guest nothing the checkout page does not.
	 *
	 * @return void
	 */
	public static function register_nonce_refresh(): void {
		add_action( 'wp_ajax_' . self::NONCE_ACTION, array( self::class, 'send_rest_nonce' ) );
		add_action( 'wp_ajax_nopriv_' . self::NONCE_ACTION, array( self::class, 'send_rest_nonce' ) );
	}

	/**
	 * Send `{ "nonce": … }`, a fresh `wp_rest` nonce for the caller's session.
	 *
	 * @return void
	 */
	public static function send_rest_nonce(): void {
		wp_send_json( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
	}

	/**
	 * The settings a checkout script mounts the picker with.
	 *
	 * @param string $plugin_url Plugin root URL, with a trailing slash.
	 * @return array{restUrl: string, nonce: string, nonceUrl: string, locale: string, timeoutMs: int, strings: array<string, string>, mapScriptUrl: string}
	 */
	public static function script_config( string $plugin_url ): array {
		return array(
			'restUrl'      => esc_url_raw( rest_url( 'zippendo/v1' ) ),
			'nonce'        => wp_create_nonce( 'wp_rest' ),
			'nonceUrl'     => esc_url_raw( admin_url( 'admin-ajax.php?action=' . self::NONCE_ACTION ) ),
			'locale'       => str_replace( '_', '-', determine_locale() ),
			'timeoutMs'    => self::timeout_ms(),
			'strings'      => PickerStrings::all(),
			'mapScriptUrl' => esc_url_raw( self::base_url( $plugin_url ) . 'service-point-picker-map.js?ver=' . rawurlencode( ZIPPENDO_WC_VERSION ) ),
		);
	}

	/**
	 * Where the picker bundle's files are served from.
	 *
	 * @param string $plugin_url Plugin root URL, with a trailing slash.
	 * @return string
	 */
	private static function base_url( string $plugin_url ): string {
		return $plugin_url . 'assets/service-point-picker/';
	}

	/**
	 * How long the browser waits for a search or a save before showing the picker's error.
	 *
	 * Saving runs a fresh service point search upstream and, in the block checkout, the cart's rates
	 * again, each bounded by the API timeout; the margin covers WordPress itself. A shorter wait would
	 * show an error for a save the store is still about to complete.
	 *
	 * @return int Milliseconds.
	 */
	public static function timeout_ms(): int {
		return ( 2 * max( 0, Client::timeout() ) + self::TIMEOUT_MARGIN ) * 1000;
	}
}
