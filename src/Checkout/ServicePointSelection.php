<?php
/**
 * Shared pickup-point resolution + selection service.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

use Zippendo\WooCommerce\Api\CheckoutApiClientInterface;
use Zippendo\WooCommerce\Api\Client;
use Zippendo\WooCommerce\Orders\OrderMeta;
use Zippendo\WooCommerce\Shipping\ShippingMethod;

defined( 'ABSPATH' ) || exit;

/**
 * The single server-side source of truth for pickup-point resolution and shopper selection, shared by
 * BOTH the classic-checkout REST controller ({@see \Zippendo\WooCommerce\Rest\CheckoutController}) and
 * the Blocks Store API ({@see \Zippendo\WooCommerce\Checkout\StoreApi}). Extracting it guarantees the
 * two checkouts validate a chosen point through byte-identical logic — a client-supplied point is NEVER
 * trusted; it is ALWAYS re-checked against a fresh {@see Client::service_points()} fetch before storing.
 *
 * Responsibilities:
 * - {@see points_for_rate()} — the list for a service-point rate near the customer destination. Serves
 *   the P2 session snapshot ({@see ShippingMethod::SESSION_SNAPSHOT_KEY}) when it is provably fresh for
 *   the current cart, else fetches fresh. Byte-identical to the P3 REST resolution.
 * - {@see select()} — validate a chosen point against a FRESH fetch and persist it via {@see SessionStore}.
 * - {@see clear()} — forget the chosen point (the picker drops it when the rate or the address changes).
 * - {@see destination()} — the shipping country and postcode the store checks a chosen point against.
 * - {@see selection_is_invalid()} — the pure "chosen SP rate × stored selection" validation matrix.
 * - {@see chosen_service_point_rate_id()} — the bare rate id of the currently-chosen Zippendo
 *   service-point shipping method, read from the live WC session (or null when none is chosen).
 *
 * Client failures are reduced to a clean, front-end-safe `WP_Error` (stable `zippendo_*` code +
 * localized message), never leaking the raw upstream code. Callers map that `WP_Error` to their own
 * error idiom (the REST route returns it; the Store API converts it to a `RouteException`).
 */
final class ServicePointSelection {

	/**
	 * Shipping-rate meta flag marking a rate as a service-point (pickup) rate. Set by
	 * {@see ShippingMethod::handle_success()} on every rate it emits.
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
	 * The API client used for all upstream calls. Constructor-injectable for tests.
	 *
	 * @var CheckoutApiClientInterface
	 */
	private CheckoutApiClientInterface $client;

	/**
	 * The session store for the chosen point. Constructor-injectable for tests.
	 *
	 * @var SessionStore
	 */
	private SessionStore $session_store;

	/**
	 * Constructor.
	 *
	 * @param CheckoutApiClientInterface|null $client        Optional client override (tests).
	 * @param SessionStore|null               $session_store Optional store override (tests).
	 */
	public function __construct( ?CheckoutApiClientInterface $client = null, ?SessionStore $session_store = null ) {
		$this->client        = $client ?? new Client();
		$this->session_store = $session_store ?? new SessionStore();
	}

	/**
	 * The pickup points for a service-point rate near a destination.
	 *
	 * Resolution order: serve the P2 session snapshot when it is provably fresh for the current cart
	 * AND carries embedded points for this rate AND the requested postcode still matches the current
	 * customer postcode; otherwise fetch fresh from Zippendo. `$fresh` skips the snapshot: after
	 * {@see select()} refused a point the snapshot still lists, the next list must not offer it again.
	 *
	 * @param string   $rate_id  The BARE rate id.
	 * @param string   $country  ISO country code (falls back to the customer's).
	 * @param string   $postcode Postcode (falls back to the customer's).
	 * @param int|null $limit    Optional limit.
	 * @param bool     $fresh    Always fetch from Zippendo.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function points_for_rate( string $rate_id, string $country, string $postcode, ?int $limit, bool $fresh = false ): array|\WP_Error {
		$points = $fresh ? null : $this->snapshot_points( $rate_id, $postcode );
		if ( null === $points ) {
			$points = $this->fresh_points( $rate_id, $country, $postcode, $limit );
		}

		return $points;
	}

	/**
	 * Validate a chosen point against a FRESH fetch for the current customer destination and, on a
	 * match, persist it. The submitted id is never trusted — it must appear in a fresh
	 * {@see Client::service_points()} result, or the request is rejected.
	 *
	 * @param string $rate_id  The BARE rate id the point belongs to.
	 * @param string $point_id The chosen point id.
	 * @return array<string, mixed>|\WP_Error The stored (normalized) point on success.
	 */
	public function select( string $rate_id, string $point_id ): array|\WP_Error {
		$destination = $this->destination();
		$points      = $this->fresh_points( $rate_id, $destination['countryCode'], $destination['postalCode'], null );
		if ( is_wp_error( $points ) ) {
			return $points;
		}

		$match = null;
		foreach ( $points as $point ) {
			if ( isset( $point['id'] ) && (string) $point['id'] === $point_id ) {
				$match = $point;
				break;
			}
		}

		if ( null === $match ) {
			return new \WP_Error(
				'zippendo_invalid_service_point',
				__( 'This service point is no longer available. Choose another one.', 'zippendo-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$this->session_store->set_selected_point( $match, $rate_id, $destination['postalCode'], $destination['countryCode'] );

		return $match;
	}

	/**
	 * Forget the chosen point. The one clear path both checkouts share: the classic REST route and the
	 * Store API update callback.
	 *
	 * @return void
	 */
	public function clear(): void {
		// WooCommerce loads the session only on front-end requests; without this a REST clear forgets nothing.
		$this->wc_cart();
		$this->session_store->clear();
	}

	/**
	 * The pure validation core: whether the chosen service-point rate lacks a valid, matching
	 * selection. Shared by the classic checkout, the Store API order gate, and any future caller.
	 *
	 * - `$chosen_bare_rate_id === null` → the chosen method is not a Zippendo service-point rate, so
	 *   there is nothing to validate (never an error).
	 * - a service-point rate is chosen but there is no valid selection → error.
	 * - a service-point rate is chosen but the selection belongs to a DIFFERENT rate → error.
	 *
	 * @param string|null                                                   $chosen_bare_rate_id Bare rate id of the chosen SP rate, or null.
	 * @param array{point?: array, rateId?: string, postcode?: string}|null $selection           The stored selection, or null.
	 * @return bool
	 */
	public static function selection_is_invalid( ?string $chosen_bare_rate_id, ?array $selection ): bool {
		if ( null === $chosen_bare_rate_id ) {
			return false;
		}

		if ( null === $selection ) {
			return true;
		}

		$selection_rate_id = isset( $selection['rateId'] ) ? (string) $selection['rateId'] : '';

		return $selection_rate_id !== $chosen_bare_rate_id;
	}

	/**
	 * The bare rate id of the currently-chosen Zippendo service-point shipping method, or null when the
	 * chosen method is not a Zippendo service-point rate. Used by the Store API to expose the live
	 * selection state to the block and to route the selection callback.
	 *
	 * Resolves from the live shipping packages when they are available (the classic-checkout validation
	 * hook, and the Blocks cart-response serialization, both run after shipping is calculated), and
	 * falls back to the P2 session rates snapshot when they are not — the Blocks cart/extensions update
	 * callback runs BEFORE the request recalculates totals, so `WC()->shipping()->get_packages()` is
	 * empty there. A rate's service-point-ness is a stable property of its id, so a (possibly stale)
	 * snapshot still answers "is the chosen rate a service-point rate?" correctly; the actual points are
	 * always re-fetched fresh for the current destination by {@see select()}.
	 *
	 * @return string|null
	 */
	public static function chosen_service_point_rate_id(): ?string {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$wc = WC();
		// `shipping` is a METHOD on WooCommerce (`WC()->shipping()`), not a property — never guard it
		// with isset(); that is always false and would silently skip detection.
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return null;
		}

		$chosen = $wc->session->get( 'chosen_shipping_methods' );
		if ( ! is_array( $chosen ) ) {
			return null;
		}

		$from_packages = self::chosen_from_live_packages( $wc, $chosen );
		if ( null !== $from_packages ) {
			return $from_packages;
		}

		return self::chosen_from_snapshot( $wc->session, $chosen );
	}

	/**
	 * Resolve the chosen service-point rate from the live shipping packages, or null when they are not
	 * populated / the chosen rate is not a Zippendo service-point rate.
	 *
	 * @param object            $wc     The `WC()` instance.
	 * @param array<int, mixed> $chosen The `chosen_shipping_methods` session value.
	 * @return string|null
	 */
	private static function chosen_from_live_packages( object $wc, array $chosen ): ?string {
		if ( ! is_callable( array( $wc, 'shipping' ) ) ) {
			return null;
		}

		$shipping = $wc->shipping();
		if ( ! is_object( $shipping ) || ! is_callable( array( $shipping, 'get_packages' ) ) ) {
			return null;
		}

		foreach ( $shipping->get_packages() as $index => $package ) {
			$chosen_id = $chosen[ $index ] ?? null;
			if ( ! is_string( $chosen_id ) || '' === $chosen_id ) {
				continue;
			}

			$rate = ( isset( $package['rates'] ) && is_array( $package['rates'] ) ) ? ( $package['rates'][ $chosen_id ] ?? null ) : null;
			if ( ! is_object( $rate ) || ! is_callable( array( $rate, 'get_method_id' ) ) || ! is_callable( array( $rate, 'get_meta_data' ) ) ) {
				continue;
			}

			if ( 'zippendo' !== (string) $rate->get_method_id() ) {
				continue;
			}

			$meta = $rate->get_meta_data();
			if ( ! is_array( $meta ) || 'yes' !== (string) ( $meta[ self::RATE_META_IS_SERVICE_POINT ] ?? '' ) ) {
				continue;
			}

			return OrderMeta::bare_rate_id( (string) ( $meta[ self::RATE_META_RATE_ID ] ?? $rate->get_id() ) );
		}

		return null;
	}

	/**
	 * Resolve the chosen service-point rate from the P2 session rates snapshot, matching a chosen
	 * (prefixed) rate id against the snapshot's service-point rates by bare id. Used when the live
	 * packages are not yet calculated for the request.
	 *
	 * @param object            $session The WC session.
	 * @param array<int, mixed> $chosen  The `chosen_shipping_methods` session value.
	 * @return string|null
	 */
	private static function chosen_from_snapshot( object $session, array $chosen ): ?string {
		if ( ! is_callable( array( $session, 'get' ) ) ) {
			return null;
		}

		$snapshot = $session->get( ShippingMethod::SESSION_SNAPSHOT_KEY );
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['rates'] ) || ! is_array( $snapshot['rates'] ) ) {
			return null;
		}

		$service_point_rates = array();
		foreach ( $snapshot['rates'] as $rate ) {
			if ( is_array( $rate ) && ! empty( $rate['isServicePoint'] ) && isset( $rate['rateId'] ) ) {
				$service_point_rates[ OrderMeta::bare_rate_id( (string) $rate['rateId'] ) ] = true;
			}
		}

		foreach ( $chosen as $chosen_id ) {
			if ( ! is_string( $chosen_id ) || '' === $chosen_id ) {
				continue;
			}
			$bare = OrderMeta::bare_rate_id( $chosen_id );
			if ( isset( $service_point_rates[ $bare ] ) ) {
				return $bare;
			}
		}

		return null;
	}

	/**
	 * The current stored selection, or null when there is none. Thin pass-through to the session store
	 * so callers need not depend on {@see SessionStore} directly.
	 *
	 * @return array{point: array<string, mixed>, rateId: string, postcode: string}|null
	 */
	public function selected_point(): ?array {
		return $this->session_store->get_selected_point();
	}

	/**
	 * Serve embedded points from the P2 session snapshot when it is provably fresh, else null.
	 *
	 * @param string $rate_id  The bare rate id.
	 * @param string $postcode The requested (form) postcode.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function snapshot_points( string $rate_id, string $postcode ): ?array {
		$session = $this->wc_session();
		if ( null === $session || ! is_callable( array( $session, 'get' ) ) ) {
			return null;
		}

		$snapshot = $session->get( ShippingMethod::SESSION_SNAPSHOT_KEY );
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['hash'], $snapshot['rates'] ) || ! is_array( $snapshot['rates'] ) ) {
			return null;
		}

		// The requested postcode must still match the current customer postcode — a shopper who has
		// re-typed their postcode is asking about a NEW area the snapshot cannot answer for.
		$customer = $this->wc_customer();
		if ( null === $customer ) {
			return null;
		}
		if ( $this->normalize_postcode( $postcode ) !== $this->normalize_postcode( (string) $customer->get_shipping_postcode() ) ) {
			return null;
		}

		// The current cart must hash to the same payload the snapshot was quoted for.
		if ( ! $this->cart_matches_snapshot( (string) $snapshot['hash'] ) ) {
			return null;
		}

		foreach ( $snapshot['rates'] as $rate ) {
			if ( ! is_array( $rate ) ) {
				continue;
			}
			if ( OrderMeta::bare_rate_id( (string) ( $rate['rateId'] ?? '' ) ) !== $rate_id ) {
				continue;
			}

			$embedded = ( isset( $rate['servicePoints'] ) && is_array( $rate['servicePoints'] ) ) ? $rate['servicePoints'] : array();
			if ( empty( $embedded ) ) {
				return null;
			}

			return $this->normalize_points( $embedded );
		}

		return null;
	}

	/**
	 * Whether any current cart shipping package hashes to the snapshot's payload hash.
	 *
	 * @param string $hash The snapshot hash to match.
	 * @return bool
	 */
	private function cart_matches_snapshot( string $hash ): bool {
		$cart = $this->wc_cart();
		if ( null === $cart || ! is_callable( array( $cart, 'get_shipping_packages' ) ) ) {
			return false;
		}

		foreach ( (array) $cart->get_shipping_packages() as $package ) {
			if ( is_array( $package ) && RatesPayload::hash( RatesPayload::build( $package ) ) === $hash ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Fetch pickup points fresh from Zippendo for a destination, normalized.
	 *
	 * @param string   $rate_id  The bare rate id.
	 * @param string   $country  ISO country code (falls back to the customer's).
	 * @param string   $postcode Postcode (falls back to the customer's).
	 * @param int|null $limit    Optional limit.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function fresh_points( string $rate_id, string $country, string $postcode, ?int $limit ): array|\WP_Error {
		$params = array(
			'rateId'      => $rate_id,
			'destination' => $this->destination_payload( $country, $postcode ),
		);
		if ( null !== $limit ) {
			$params['limit'] = $limit;
		}

		$result = $this->client->service_points( $params );
		if ( is_wp_error( $result ) ) {
			return $this->clean_client_error( $result );
		}

		$raw = ( isset( $result['servicePoints'] ) && is_array( $result['servicePoints'] ) ) ? $result['servicePoints'] : array();

		return $this->normalize_points( $raw );
	}

	/**
	 * Build the destination payload for a service-points lookup, filling in city/address (and any
	 * missing country/postcode) from the current customer when available.
	 *
	 * @param string $country  ISO country code.
	 * @param string $postcode Postcode.
	 * @return array<string, string>
	 */
	private function destination_payload( string $country, string $postcode ): array {
		$customer = $this->wc_customer();

		if ( '' === $country && null !== $customer ) {
			$country = (string) $customer->get_shipping_country();
		}
		if ( '' === $postcode && null !== $customer ) {
			$postcode = (string) $customer->get_shipping_postcode();
		}

		$destination = array(
			'countryCode' => $country,
			'postalCode'  => $postcode,
		);

		if ( null !== $customer ) {
			$city = (string) $customer->get_shipping_city();
			if ( '' !== $city ) {
				$destination['city'] = $city;
			}
			$address1 = (string) $customer->get_shipping_address_1();
			if ( '' !== $address1 ) {
				$destination['address1'] = $address1;
			}
		}

		return $destination;
	}

	/**
	 * The customer's shipping country and postcode, from `WC()->customer`: what {@see select()} checks a
	 * point against, so the picker searches for exactly this.
	 *
	 * @return array{countryCode: string, postalCode: string}
	 */
	public function destination(): array {
		$customer = $this->wc_customer();
		if ( null === $customer ) {
			return array(
				'countryCode' => '',
				'postalCode'  => '',
			);
		}

		return array(
			'countryCode' => (string) $customer->get_shipping_country(),
			'postalCode'  => (string) $customer->get_shipping_postcode(),
		);
	}

	/**
	 * Normalize a raw points array (API or snapshot-embedded shape) to the canonical point shape,
	 * dropping any element missing an id or name.
	 *
	 * @param array<int, mixed> $raw Raw points.
	 * @return array<int, array<string, mixed>>
	 */
	private function normalize_points( array $raw ): array {
		$points = array();
		foreach ( $raw as $entry ) {
			$point = $this->normalize_point( $entry );
			if ( null !== $point ) {
				$points[] = $point;
			}
		}

		return $points;
	}

	/**
	 * Normalize a single point. Maps the API's `servicePointId` to the canonical `id`; keeps the
	 * display-only `distance` and `openingHours` when present ({@see OrderMeta::canonical_point()} leaves
	 * both out of the order). Returns null when it lacks an id or name.
	 *
	 * @param mixed $entry A raw point.
	 * @return array<string, mixed>|null
	 */
	private function normalize_point( $entry ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		$id = '';
		if ( isset( $entry['servicePointId'] ) && '' !== (string) $entry['servicePointId'] ) {
			$id = (string) $entry['servicePointId'];
		} elseif ( isset( $entry['id'] ) && '' !== (string) $entry['id'] ) {
			$id = (string) $entry['id'];
		}

		$name = isset( $entry['name'] ) ? (string) $entry['name'] : '';
		if ( '' === $id || '' === $name ) {
			return null;
		}

		$point = array(
			'id'          => $id,
			'name'        => $name,
			'address1'    => isset( $entry['address1'] ) ? (string) $entry['address1'] : '',
			'postalCode'  => isset( $entry['postalCode'] ) ? (string) $entry['postalCode'] : '',
			'city'        => isset( $entry['city'] ) ? (string) $entry['city'] : '',
			'countryCode' => isset( $entry['countryCode'] ) ? (string) $entry['countryCode'] : '',
		);

		if ( isset( $entry['address2'] ) && '' !== (string) $entry['address2'] ) {
			$point['address2'] = (string) $entry['address2'];
		}
		if ( isset( $entry['lat'] ) && is_numeric( $entry['lat'] ) ) {
			$point['lat'] = (float) $entry['lat'];
		}
		if ( isset( $entry['lng'] ) && is_numeric( $entry['lng'] ) ) {
			$point['lng'] = (float) $entry['lng'];
		}
		if ( isset( $entry['distance'] ) && is_numeric( $entry['distance'] ) ) {
			$point['distance'] = (float) $entry['distance'];
		}
		$hours = $this->opening_hours( $entry['openingHours'] ?? null );
		if ( array() !== $hours ) {
			$point['openingHours'] = $hours;
		}

		return $point;
	}

	/**
	 * The carrier's opening-hours lines, or none when the value is not a list of text.
	 *
	 * @param mixed $value Raw `openingHours`.
	 * @return array<int, string>
	 */
	private function opening_hours( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$lines = array();
		foreach ( $value as $line ) {
			if ( ! is_string( $line ) ) {
				return array();
			}
			if ( '' !== trim( $line ) ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * Reduce a client `WP_Error` to a clean, front-end-safe error (stable code + localized message),
	 * never leaking the raw upstream code.
	 *
	 * @param \WP_Error $error The client error.
	 * @return \WP_Error
	 */
	private function clean_client_error( \WP_Error $error ): \WP_Error {
		$data   = $error->get_error_data();
		$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 502;
		if ( $status < 400 ) {
			$status = 502;
		}

		return new \WP_Error(
			'zippendo_service_points_unavailable',
			__( 'Service points could not be loaded. Try again.', 'zippendo-for-woocommerce' ),
			array( 'status' => $status )
		);
	}

	/**
	 * Normalize a postcode for comparison.
	 *
	 * @param string $postcode Raw postcode.
	 * @return string
	 */
	private function normalize_postcode( string $postcode ): string {
		return strtoupper( str_replace( ' ', '', trim( $postcode ) ) );
	}

	/**
	 * The WC cart, loading it into this (REST) request if needed. `wc_load_cart()` also initializes
	 * the session + customer from the request's WooCommerce session cookie.
	 *
	 * @return object|null
	 */
	private function wc_cart(): ?object {
		$wc = $this->wc();
		if ( null === $wc ) {
			return null;
		}

		if ( ( ! isset( $wc->cart ) || ! is_object( $wc->cart ) ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
			$wc = $this->wc();
		}

		return ( null !== $wc && isset( $wc->cart ) && is_object( $wc->cart ) ) ? $wc->cart : null;
	}

	/**
	 * The WC customer, loading the cart (which initializes the customer) into this request if needed.
	 *
	 * @return object|null
	 */
	private function wc_customer(): ?object {
		$wc = $this->wc();
		if ( null === $wc ) {
			return null;
		}

		if ( ( ! isset( $wc->customer ) || ! is_object( $wc->customer ) ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
			$wc = $this->wc();
		}

		return ( null !== $wc && isset( $wc->customer ) && is_object( $wc->customer ) ) ? $wc->customer : null;
	}

	/**
	 * The WC session, or null when unavailable.
	 *
	 * @return object|null
	 */
	private function wc_session(): ?object {
		$wc = $this->wc();

		return ( null !== $wc && isset( $wc->session ) && is_object( $wc->session ) ) ? $wc->session : null;
	}

	/**
	 * The `WC()` instance, or null when WooCommerce is unavailable.
	 *
	 * @return object|null
	 */
	private function wc(): ?object {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$wc = WC();

		return is_object( $wc ) ? $wc : null;
	}
}
