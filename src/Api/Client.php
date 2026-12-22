<?php
/**
 * HTTP client for the Zippendo public checkout API.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Api;

use Zippendo\WooCommerce\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Thin `wp_remote_get()`/`wp_remote_post()` wrapper for the frozen checkout API contract
 * (`ping`, `rates`, `service-points`, and the picker's map and pins). Every method returns either the decoded JSON payload
 * (an array) on success, or a `WP_Error` with a stable code:
 *
 * - `zippendo_auth_error`  — the API returned 401 (invalid/revoked checkout key).
 * - `zippendo_http_error`  — any other non-2xx response.
 * - `zippendo_bad_response` — a 2xx response whose body wasn't valid JSON.
 * - a transport-layer `WP_Error` is returned as-is (passthrough) — whatever `wp_remote_*`
 *   produced (e.g. `http_request_failed`) is more specific than anything we could invent here.
 *
 * The checkout key is read from the `zippendo_checkout_key` option and is NEVER written to the
 * WooCommerce log, regardless of the debug setting.
 */
final class Client implements CheckoutApiClientInterface {

	/**
	 * Default Zippendo API base URL, used when no constant/filter/option overrides it.
	 *
	 * @var string
	 */
	private const DEFAULT_BASE_URL = 'https://api.zippendo.com';

	/**
	 * Default request timeout, in seconds. Overridable via the `zippendo_api_timeout` filter.
	 *
	 * @var int
	 */
	private const DEFAULT_TIMEOUT = 5;

	/**
	 * The longest wait for {@see Client::picker()}, in seconds. The map and pins are extras on a service point search
	 * the shopper is waiting for, so they get less time than the points themselves.
	 *
	 * @var int
	 */
	private const PICKER_TIMEOUT = 3;

	/**
	 * `wc_get_logger()` source used for every Zippendo log entry.
	 *
	 * @var string
	 */
	private const LOG_SOURCE = 'zippendo';

	/**
	 * Ping the checkout connection (`GET /woocommerce/checkout/ping`).
	 *
	 * @return array|\WP_Error `{channelId, siteUrl?, orgName}` on success.
	 */
	public function ping(): array|\WP_Error {
		$result = $this->request( 'GET', '/woocommerce/checkout/ping' );

		return $this->validate_shape(
			$result,
			static function ( array $decoded ): bool {
				return isset( $decoded['channelId'], $decoded['orgName'] )
					&& is_string( $decoded['channelId'] )
					&& is_string( $decoded['orgName'] );
			}
		);
	}

	/**
	 * Calculate live checkout rates (`POST /woocommerce/checkout/rates`).
	 *
	 * @param array $payload `{destination, cart}` per the frozen checkout contract.
	 * @return array|\WP_Error `{rates: [...]}` on success.
	 */
	public function rates( array $payload ): array|\WP_Error {
		$result = $this->request( 'POST', '/woocommerce/checkout/rates', $payload );

		return $this->validate_shape(
			$result,
			static function ( array $decoded ): bool {
				return isset( $decoded['rates'] ) && is_array( $decoded['rates'] );
			}
		);
	}

	/**
	 * Search service/pickup points (`POST /woocommerce/checkout/service-points`).
	 *
	 * @param array $params `{rateId, destination, limit?}` per the frozen checkout contract.
	 * @return array|\WP_Error `{servicePoints: [...]}` on success.
	 */
	public function service_points( array $params ): array|\WP_Error {
		$result = $this->request( 'POST', '/woocommerce/checkout/service-points', $params );

		return $this->validate_shape(
			$result,
			static function ( array $decoded ): bool {
				return isset( $decoded['servicePoints'] ) && is_array( $decoded['servicePoints'] );
			}
		);
	}

	/**
	 * The service point picker's map key and carrier pins (`GET /checkout/picker`), waiting at most
	 * {@see Client::PICKER_TIMEOUT} seconds, or the API timeout when that is shorter.
	 *
	 * @return array|\WP_Error `{map: {googleMapsApiKey} | null, pins: {carrierSlug: dataUri}, pinsComplete?: bool}`
	 *                        on success; `pinsComplete` is false when Zippendo left pins out to answer in time, and
	 *                        absent from an API that predates it.
	 */
	public function picker(): array|\WP_Error {
		$result = $this->request( 'GET', '/checkout/picker', null, max( 1, min( self::PICKER_TIMEOUT, self::timeout() ) ) );

		return $this->validate_shape(
			$result,
			static function ( array $decoded ): bool {
				return array_key_exists( 'map', $decoded ) && isset( $decoded['pins'] ) && is_array( $decoded['pins'] )
					&& ( ! array_key_exists( 'pinsComplete', $decoded ) || is_bool( $decoded['pinsComplete'] ) );
			}
		);
	}

	/**
	 * Apply an endpoint-specific minimal shape check to a `request()` result, passing `WP_Error`s
	 * (transport/auth/http errors already identified by `request()`) through untouched.
	 *
	 * A 2xx response that decodes as JSON but doesn't have the shape its endpoint contractually
	 * guarantees (e.g. `{}` or `[1,2,3]` where `{channelId, orgName}` is required) is exactly the
	 * kind of failure the "Test connection" button — and any real caller — needs surfaced as an
	 * error, not silently treated as success with missing/empty fields.
	 *
	 * @param array|\WP_Error $result  The result from {@see Client::request()}.
	 * @param callable        $is_valid Receives the decoded array, returns whether its shape is acceptable.
	 * @return array|\WP_Error
	 */
	private function validate_shape( array|\WP_Error $result, callable $is_valid ): array|\WP_Error {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! $is_valid( $result ) ) {
			$this->log_error( 'Zippendo API response did not match the expected shape.' );

			return $this->bad_response_error();
		}

		return $result;
	}

	/**
	 * The upstream request timeout in seconds: the `zippendo_api_timeout` filter over the default.
	 *
	 * @return int
	 */
	public static function timeout(): int {
		return (int) apply_filters( 'zippendo_api_timeout', self::DEFAULT_TIMEOUT );
	}

	/**
	 * Perform one request and normalize the result.
	 *
	 * @param string     $method  HTTP method — 'GET' or 'POST'.
	 * @param string     $path    Path appended to the resolved base URL.
	 * @param array|null $body    JSON body for POST requests, or null for GET.
	 * @param int|null   $timeout Seconds to wait; null for {@see Client::timeout()}.
	 * @return array|\WP_Error
	 */
	private function request( string $method, string $path, ?array $body = null, ?int $timeout = null ): array|\WP_Error {
		$url  = $this->resolve_base_url() . $path;
		$args = array(
			'timeout' => $timeout ?? self::timeout(),
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->checkout_key(),
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$this->log_debug( sprintf( 'Requesting %1$s %2$s', $method, $path ) );

		$response = 'GET' === $method ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->log_error( sprintf( 'Transport error calling %1$s: %2$s', $path, $response->get_error_message() ) );

			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 401 === $status ) {
			$this->log_error( sprintf( 'Authentication failed calling %1$s (HTTP 401).', $path ) );

			return new \WP_Error(
				'zippendo_auth_error',
				__( 'Zippendo did not accept this checkout key. In Zippendo, generate a new checkout token for this webshop and paste it here.', 'zippendo-for-woocommerce' ),
				array( 'status' => $status )
			);
		}

		if ( $status < 200 || $status >= 300 ) {
			$this->log_error( sprintf( 'Zippendo API error calling %1$s (HTTP %2$d).', $path, $status ) );

			return new \WP_Error(
				'zippendo_http_error',
				sprintf(
					// translators: %d is the HTTP status code Zippendo returned.
					__( 'Zippendo could not answer right now (error %d). Try again in a moment.', 'zippendo-for-woocommerce' ),
					$status
				),
				array( 'status' => $status )
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			$this->log_error( sprintf( 'Unreadable response from %1$s (HTTP %2$d).', $path, $status ) );

			return $this->bad_response_error();
		}

		$this->log_debug( sprintf( 'Response %1$s %2$s: HTTP %3$d', $method, $path, $status ) );

		return $decoded;
	}

	/**
	 * Build the `zippendo_bad_response` error shared by a JSON-decode failure in `request()` and
	 * an endpoint-shape failure in `validate_shape()`.
	 *
	 * @return \WP_Error
	 */
	private function bad_response_error(): \WP_Error {
		return new \WP_Error(
			'zippendo_bad_response',
			__( 'Something went wrong while contacting Zippendo. Try again in a moment.', 'zippendo-for-woocommerce' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Resolve the Zippendo API base URL.
	 *
	 * Precedence (highest first):
	 * 1. The `ZIPPENDO_API_BASE` constant (hard override, e.g. for a self-hosted environment).
	 * 2. The `zippendo_api_base_url` filter.
	 * 3. The hidden `zippendo_api_base` option (set directly, e.g. for wp-env).
	 * 4. {@see Client::DEFAULT_BASE_URL}.
	 *
	 * @return string Base URL with no trailing slash.
	 */
	private function resolve_base_url(): string {
		if ( defined( 'ZIPPENDO_API_BASE' ) && '' !== (string) ZIPPENDO_API_BASE ) {
			return rtrim( (string) ZIPPENDO_API_BASE, '/' );
		}

		$option = get_option( Settings::OPTION_API_BASE, '' );
		$base   = ( is_string( $option ) && '' !== $option ) ? $option : self::DEFAULT_BASE_URL;

		/**
		 * Filters the Zippendo API base URL. Not applied when `ZIPPENDO_API_BASE` is defined —
		 * that constant is the hard override and takes precedence over this filter.
		 *
		 * @param string $base The base URL that would otherwise be used.
		 */
		$filtered = apply_filters( 'zippendo_api_base_url', $base );

		return rtrim( (string) $filtered, '/' );
	}

	/**
	 * The stored checkout key, or an empty string if none is set.
	 *
	 * @return string
	 */
	private function checkout_key(): string {
		return (string) get_option( Settings::OPTION_CHECKOUT_KEY, '' );
	}

	/**
	 * Whether verbose request/response logging is enabled.
	 *
	 * @return bool
	 */
	private function debug_enabled(): bool {
		return 'yes' === get_option( Settings::OPTION_DEBUG, 'no' );
	}

	/**
	 * Log an error — always, regardless of the debug setting. Never includes the checkout key.
	 *
	 * @param string $message Log message.
	 * @return void
	 */
	private function log_error( string $message ): void {
		wc_get_logger()->error( $message, array( 'source' => self::LOG_SOURCE ) );
	}

	/**
	 * Log a request/response summary — only when debug logging is enabled. Never includes the
	 * checkout key or the Authorization header.
	 *
	 * @param string $message Log message.
	 * @return void
	 */
	private function log_debug( string $message ): void {
		if ( ! $this->debug_enabled() ) {
			return;
		}

		wc_get_logger()->debug( $message, array( 'source' => self::LOG_SOURCE ) );
	}
}
