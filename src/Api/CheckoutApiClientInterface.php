<?php
/**
 * Contract for the Zippendo checkout API client.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/**
 * The checkout API surface {@see CheckoutController} (and later, the public checkout handlers)
 * depend on. {@see Client} is the real `wp_remote_*`-backed implementation; this interface exists
 * so callers can depend on the contract rather than the concrete (and deliberately `final`) class
 * — including in tests, where PHP cannot generate a test double for a `final` class.
 */
interface CheckoutApiClientInterface {

	/**
	 * Ping the checkout connection (`GET /woocommerce/checkout/ping`).
	 *
	 * @return array|\WP_Error `{channelId, siteUrl?, orgName}` on success.
	 */
	public function ping(): array|\WP_Error;

	/**
	 * Calculate live checkout rates (`POST /woocommerce/checkout/rates`).
	 *
	 * @param array $payload `{destination, cart}` per the frozen checkout contract.
	 * @return array|\WP_Error `{rates: [...]}` on success.
	 */
	public function rates( array $payload ): array|\WP_Error;

	/**
	 * Search service/pickup points (`POST /woocommerce/checkout/service-points`).
	 *
	 * @param array $params `{rateId, destination, limit?}` per the frozen checkout contract.
	 * @return array|\WP_Error `{servicePoints: [...]}` on success.
	 */
	public function service_points( array $params ): array|\WP_Error;

	/**
	 * The service point picker's map key and carrier pins (`GET /checkout/picker`).
	 *
	 * @return array|\WP_Error `{map: {googleMapsApiKey} | null, pins: {carrierSlug: dataUri}}` on success.
	 */
	public function picker(): array|\WP_Error;
}
