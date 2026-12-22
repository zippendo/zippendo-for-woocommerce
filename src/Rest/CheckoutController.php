<?php
/**
 * WP REST proxy for the checkout connection-check and the service point picker.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Rest;

use Zippendo\WooCommerce\Api\CheckoutApiClientInterface;
use Zippendo\WooCommerce\Api\Client;
use Zippendo\WooCommerce\Api\PickerConfig;
use Zippendo\WooCommerce\Checkout\ServicePointSelection;
use Zippendo\WooCommerce\Checkout\SessionStore;
use Zippendo\WooCommerce\Orders\OrderMeta;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `zippendo/v1` REST routes:
 *
 * - `GET  /connection-check` — admin-only "Test connection" proxy (P1). Pings Zippendo server-side
 *   so the checkout key never reaches the browser.
 * - `GET  /service-points`   — the pickup-point list the service point picker shows, in both checkouts, with
 *   the merchant's map key and the rate's carrier pin ({@see PickerConfig}).
 * - `POST /service-point`    — validate-and-store a shopper's chosen point (classic checkout).
 * - `DELETE /service-point`  — forget it, when the picker drops it after a rate or address change.
 *
 * The checkout routes are guarded by the `wp_rest` nonce (works for guests + logged-in), never a
 * capability. They delegate to the shared {@see ServicePointSelection} service (the SAME fresh-fetch
 * validation the Blocks Store API uses), so the client-supplied blob is never trusted: the selected
 * point is ALWAYS re-checked against a fresh {@see Client::service_points()} fetch before storing.
 * Client failures surface as clean REST errors (a stable `zippendo_*` code + a localized message),
 * never the raw upstream `WP_Error` internals.
 */
final class CheckoutController {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private const REST_NAMESPACE = 'zippendo/v1';

	/**
	 * The API client used for the admin connection-check ping. Constructor-injectable for tests.
	 *
	 * @var CheckoutApiClientInterface
	 */
	private CheckoutApiClientInterface $client;

	/**
	 * The shared pickup-point resolution + selection service. Constructor-injectable for tests.
	 *
	 * @var ServicePointSelection
	 */
	private ServicePointSelection $selection;

	/**
	 * The picker's map key and carrier pins, cached.
	 *
	 * @var PickerConfig
	 */
	private PickerConfig $picker_config;

	/**
	 * Constructor.
	 *
	 * @param CheckoutApiClientInterface|null $client        Optional client override (tests).
	 * @param SessionStore|null               $session_store Optional store override (tests).
	 */
	public function __construct( ?CheckoutApiClientInterface $client = null, ?SessionStore $session_store = null ) {
		$this->client        = $client ?? new Client();
		$this->selection     = new ServicePointSelection( $this->client, $session_store ?? new SessionStore() );
		$this->picker_config = new PickerConfig( $this->client );
	}

	/**
	 * Register all `zippendo/v1` routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/connection-check',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'connection_check' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/service-points',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_service_points' ),
				'permission_callback' => array( $this, 'verify_nonce' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/service-point',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'set_service_point' ),
					'permission_callback' => array( $this, 'verify_nonce' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear_service_point' ),
					'permission_callback' => array( $this, 'verify_nonce' ),
				),
			)
		);
	}

	/**
	 * Permission callback for the admin-only connection-check route.
	 *
	 * @return bool
	 */
	public function permission_check(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Permission callback for the checkout routes: a valid `wp_rest` nonce. Works logged-out (the
	 * nonce is tied to the session, not a login), so guest checkout is supported.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool
	 */
	public function verify_nonce( \WP_REST_Request $request ): bool {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );

		return false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * `GET /zippendo/v1/connection-check` — ping Zippendo and report the result.
	 *
	 * @return array|\WP_Error `{ok: true, orgName, siteUrl?}` on success.
	 */
	public function connection_check(): array|\WP_Error {
		$result = $this->client->ping();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'ok'      => true,
			'orgName' => $result['orgName'] ?? '',
			'siteUrl' => $result['siteUrl'] ?? null,
		);
	}

	/**
	 * `GET /zippendo/v1/service-points` — pickup points for a service-point rate near a destination.
	 *
	 * Zippendo is asked for the map and pins only once points were found, and that answer never fails the search.
	 *
	 * @param \WP_REST_Request $request The request (`rate_id`, `postcode`, `country`, `limit`; `fresh=1`
	 *                                  skips the session snapshot).
	 * @return array|\WP_Error `{servicePoints: [...], map: {googleMapsApiKey} | null, pin: string | null}`.
	 */
	public function get_service_points( \WP_REST_Request $request ): array|\WP_Error {
		$rate_id = OrderMeta::bare_rate_id( trim( (string) $request->get_param( 'rate_id' ) ) );
		if ( '' === $rate_id ) {
			return new \WP_Error(
				'zippendo_missing_rate_id',
				__( 'A rate id is required.', 'zippendo-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$postcode = trim( (string) $request->get_param( 'postcode' ) );
		$country  = trim( (string) $request->get_param( 'country' ) );
		$limit    = $this->clamp_limit( $request->get_param( 'limit' ) );
		$fresh    = '1' === (string) $request->get_param( 'fresh' );

		$points = $this->selection->points_for_rate( $rate_id, $country, $postcode, $limit, $fresh );
		if ( is_wp_error( $points ) ) {
			return $points;
		}

		$picker = array() === $points
			? array(
				'map' => null,
				'pin' => null,
			)
			: $this->picker_config->for_rate( $rate_id );

		return array(
			'servicePoints' => $points,
			'map'           => $picker['map'],
			'pin'           => $picker['pin'],
		);
	}

	/**
	 * `POST /zippendo/v1/service-point` — validate a chosen point against a FRESH fetch and store it.
	 *
	 * @param \WP_REST_Request $request The request (`{rate_id, service_point_id}`).
	 * @return array|\WP_Error `{servicePoint: {...}}` on success.
	 */
	public function set_service_point( \WP_REST_Request $request ): array|\WP_Error {
		$body     = $request->get_json_params();
		$body     = is_array( $body ) ? $body : array();
		$rate_id  = OrderMeta::bare_rate_id( trim( (string) ( $body['rate_id'] ?? '' ) ) );
		$point_id = trim( (string) ( $body['service_point_id'] ?? '' ) );

		if ( '' === $rate_id || '' === $point_id ) {
			return new \WP_Error(
				'zippendo_missing_service_point',
				__( 'A rate id and a service point id are required.', 'zippendo-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->selection->select( $rate_id, $point_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array( 'servicePoint' => $result );
	}

	/**
	 * `DELETE /zippendo/v1/service-point` — forget the shopper's chosen point.
	 *
	 * @return array{servicePoint: null}
	 */
	public function clear_service_point(): array {
		$this->selection->clear();

		return array( 'servicePoint' => null );
	}

	/**
	 * Clamp a requested limit to a sane 1..50, or null when absent/invalid.
	 *
	 * @param mixed $value Raw limit param.
	 * @return int|null
	 */
	private function clamp_limit( $value ): ?int {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$limit = (int) $value;
		if ( $limit < 1 ) {
			return null;
		}

		return min( $limit, 50 );
	}
}
