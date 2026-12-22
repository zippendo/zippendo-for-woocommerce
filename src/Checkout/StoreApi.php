<?php
/**
 * Blocks (Store API) checkout integration: pickup-point extension data, selection callback, order gate.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Zippendo\WooCommerce\Api\CheckoutApiClientInterface;
use Zippendo\WooCommerce\Orders\OrderMeta;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the service point picker into the modern **Blocks** checkout (`woocommerce/checkout`), the
 * default on new stores. It is the Store API counterpart to {@see ClassicCheckout}: both funnel through
 * the shared {@see ServicePointSelection} (fresh-fetch validation) and the shared {@see OrderMeta::write()}
 * (the single canonical-meta funnel), so the stored contract is byte-identical regardless of checkout.
 *
 * Three Store API surfaces, all registered on `woocommerce_blocks_loaded` (see {@see register()}):
 *
 * 1. **Endpoint data** — extends the Cart schema (`woocommerce_store_api_register_endpoint_data`,
 *    endpoint `cart`, namespace `zippendo`) so the checkout block can read the live selection state
 *    from `cartData.extensions.zippendo`. {@see cart_extension_data()} recomputes on every cart fetch:
 *    the chosen service point rate, the stored point and the shipping destination the store checks a
 *    point against, which the picker searches for (the cart's own address changes with every key press).
 *    The points themselves come from the `zippendo/v1/service-points` REST route when the picker asks.
 * 2. **Update callback** — `woocommerce_store_api_register_update_callback`, namespace `zippendo`. The
 *    block posts `{action:'select-service-point', servicePointId}`; {@see handle_update()} routes it to
 *    the shared {@see ServicePointSelection::select()} (fresh-fetch validation + persist). An invalid
 *    selection throws a {@see RouteException} — the Blocks-idiomatic exception the cart/extensions route
 *    converts to a clean `{code, message}` error response (verified against
 *    `StoreApi/Routes/V1/CartExtensions.php` + `AbstractCartRoute::get_response()` in WC 10.9).
 *    `{action:'clear-service-point'}` forgets the point ({@see ServicePointSelection::clear()}).
 * 3. **Order processing** — `woocommerce_store_api_checkout_update_order_from_request` gates placement
 *    ({@see update_order_from_request()}: a service-point order with no valid selection throws
 *    `zippendo_service_point_required`, but ONLY on the final POST — the hook also fires on the
 *    draft-update PUT, which WooCommerce itself guards with the same `'POST' === get_method()` check)
 *    and stamps the canonical meta via {@see OrderMeta::write()}. `woocommerce_store_api_checkout_order_processed`
 *    then clears the stored selection ({@see clear_selection()}).
 */
final class StoreApi {

	/**
	 * The Store API extension namespace: the key the block's data lives under
	 * (`cartData.extensions.zippendo`) and the update-callback namespace.
	 *
	 * @var string
	 */
	public const EXTENSION_NAMESPACE = 'zippendo';

	/**
	 * The Cart Store API endpoint identifier we extend (verified: `CartSchema::IDENTIFIER === 'cart'`
	 * in `StoreApi/Schemas/V1/CartSchema.php`). Used as a literal to avoid a hard dependency on the WC
	 * class at registration time.
	 *
	 * @var string
	 */
	private const CART_ENDPOINT = 'cart';

	/**
	 * The update-callback action that stores the chosen point.
	 *
	 * @var string
	 */
	private const ACTION_SELECT = 'select-service-point';

	/**
	 * The update-callback action that forgets it.
	 *
	 * @var string
	 */
	private const ACTION_CLEAR = 'clear-service-point';

	/**
	 * Shared pickup-point resolution + selection service. Injectable for tests.
	 *
	 * @var ServicePointSelection
	 */
	private ServicePointSelection $selection;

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
	 * Constructor.
	 *
	 * @param CheckoutApiClientInterface|null $client        Optional client override (tests).
	 * @param SessionStore|null               $session_store Optional store override (tests).
	 * @param OrderMeta|null                  $order_meta    Optional writer override (tests).
	 */
	public function __construct( ?CheckoutApiClientInterface $client = null, ?SessionStore $session_store = null, ?OrderMeta $order_meta = null ) {
		$this->session_store = $session_store ?? new SessionStore();
		$this->selection     = new ServicePointSelection( $client, $this->session_store );
		$this->order_meta    = $order_meta ?? new OrderMeta( $this->session_store );
	}

	/**
	 * Register every Store API surface. Call once on `woocommerce_blocks_loaded`.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_endpoint_data();
		$this->register_update_callback();

		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'update_order_from_request' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'clear_selection' ) );
	}

	/**
	 * Extend the Cart schema with the `zippendo` pickup-point state.
	 *
	 * @return void
	 */
	public function register_endpoint_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => self::CART_ENDPOINT,
				'namespace'       => self::EXTENSION_NAMESPACE,
				'data_callback'   => array( $this, 'cart_extension_data' ),
				'schema_callback' => array( $this, 'cart_extension_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Register the `select-service-point` update callback.
	 *
	 * @return void
	 */
	public function register_update_callback(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::EXTENSION_NAMESPACE,
				'callback'  => array( $this, 'handle_update' ),
			)
		);
	}

	/**
	 * The Cart-endpoint extension data exposed to the block as `cartData.extensions.zippendo`.
	 *
	 * Recomputed on every cart fetch, without calling Zippendo. Defensive by contract: it must always
	 * return an array and never throw (a throw here would break the whole cart response), so any
	 * failure degrades to the "no pickup point in play" shape.
	 *
	 * @return array{selectedRateIsServicePoint: bool, rateId: string|null, selectedServicePoint: array<string, mixed>|null, destination: array{countryCode: string, postalCode: string}}
	 */
	public function cart_extension_data(): array {
		try {
			$chosen_rate = ServicePointSelection::chosen_service_point_rate_id();

			return array(
				'selectedRateIsServicePoint' => null !== $chosen_rate,
				'rateId'                     => $chosen_rate,
				'selectedServicePoint'       => $this->stored_point_for_rate( $chosen_rate ),
				'destination'                => $this->selection->destination(),
			);
		} catch ( \Throwable $e ) {
			return array(
				'selectedRateIsServicePoint' => false,
				'rateId'                     => null,
				'selectedServicePoint'       => null,
				'destination'                => array(
					'countryCode' => '',
					'postalCode'  => '',
				),
			);
		}
	}

	/**
	 * The schema describing {@see cart_extension_data()} (Store API extension schema).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function cart_extension_schema(): array {
		return array(
			'selectedRateIsServicePoint' => array(
				'description' => __( 'Whether the currently-chosen shipping rate is a Zippendo service-point rate.', 'zippendo-for-woocommerce' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'rateId'                     => array(
				'description' => __( 'The bare Zippendo rate id of the chosen service-point rate, or null.', 'zippendo-for-woocommerce' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'selectedServicePoint'       => array(
				'description' => __( 'The service point the shopper has selected for the chosen rate, or null.', 'zippendo-for-woocommerce' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'destination'                => array(
				'description' => __( 'The shipping country and postcode a chosen service point must be near.', 'zippendo-for-woocommerce' ),
				'type'        => 'object',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'properties'  => array(
					'countryCode' => array( 'type' => 'string' ),
					'postalCode'  => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Handle a `zippendo` cart/extensions update. Routes `select-service-point` to the shared
	 * fresh-fetch validation + persist; an invalid selection throws a {@see RouteException} the Store
	 * API surfaces as a clean error. `clear-service-point` forgets the point.
	 *
	 * @param mixed $data The extension payload (`{action, servicePointId}`).
	 * @return void
	 * @throws RouteException When the selection is missing or cannot be validated.
	 */
	public function handle_update( $data ): void {
		$data   = is_array( $data ) ? $data : array();
		$action = isset( $data['action'] ) ? (string) $data['action'] : '';
		if ( self::ACTION_CLEAR === $action ) {
			$this->selection->clear();
			return;
		}
		if ( self::ACTION_SELECT !== $action ) {
			return;
		}

		$point_id = isset( $data['servicePointId'] ) ? trim( (string) $data['servicePointId'] ) : '';
		$rate_id  = ServicePointSelection::chosen_service_point_rate_id();

		if ( null === $rate_id || '' === $point_id ) {
			throw new RouteException(
				'zippendo_service_point_invalid_request',
				esc_html__( 'Choose a shipping method that delivers to a service point, then choose your service point.', 'zippendo-for-woocommerce' ),
				400
			);
		}

		$result = $this->selection->select( $rate_id, $point_id );
		if ( is_wp_error( $result ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- code is a machine identifier, message is esc_html'd, status is an int.
			throw new RouteException(
				(string) $result->get_error_code(),
				esc_html( (string) $result->get_error_message() ),
				$this->error_status( $result )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Gate + stamp on the order being placed via the Blocks checkout.
	 *
	 * A service-point order with no valid, rate-matching selection is blocked — but only on the FINAL
	 * placement (`POST`); the same hook fires on the draft-update `PUT` while the shopper is still
	 * filling the form, and WooCommerce itself guards its own throws in this method with the identical
	 * `'POST' === $request->get_method()` check (see `StoreApi/Utilities/CheckoutTrait.php`). Otherwise
	 * the canonical meta is stamped via the shared {@see OrderMeta::write()}.
	 *
	 * @param mixed $order   The order (`WC_Order`).
	 * @param mixed $request The Store API request (`WP_REST_Request`).
	 * @return void
	 * @throws RouteException When a service-point order is placed with no valid selection.
	 */
	public function update_order_from_request( $order, $request ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$chosen_rate = $this->order_meta->service_point_rate_id( $order );
		$selection   = $this->session_store->get_selected_point();

		if ( ServicePointSelection::selection_is_invalid( $chosen_rate, $selection ) ) {
			if ( $this->is_final_placement( $request ) ) {
				throw new RouteException(
					'zippendo_service_point_required',
					esc_html__( 'Please choose a service point for your delivery.', 'zippendo-for-woocommerce' ),
					400
				);
			}

			return;
		}

		$this->order_meta->write( $order );
	}

	/**
	 * Clear the stored selection once the Blocks order has been processed.
	 *
	 * @param mixed $order The processed order (unused; part of the hook signature).
	 * @return void
	 */
	public function clear_selection( $order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $order is part of the woocommerce_store_api_checkout_order_processed signature.
		$this->session_store->clear();
	}

	/**
	 * The stored point for a rate, or null when there is no selection or it belongs to a different
	 * rate (matches {@see OrderMeta::write()}'s rate-match guard, so the block only preselects a point
	 * that will actually be stamped onto the order).
	 *
	 * @param string|null $rate_id The chosen bare rate id, or null.
	 * @return array<string, mixed>|null
	 */
	private function stored_point_for_rate( ?string $rate_id ): ?array {
		if ( null === $rate_id ) {
			return null;
		}

		$selection = $this->session_store->get_selected_point();
		if ( ! is_array( $selection ) || ! isset( $selection['rateId'], $selection['point'] ) ) {
			return null;
		}
		if ( (string) $selection['rateId'] !== $rate_id ) {
			return null;
		}

		return is_array( $selection['point'] ) ? $selection['point'] : null;
	}

	/**
	 * Whether the current Store API request is the final order placement (a `POST`).
	 *
	 * @param mixed $request The request.
	 * @return bool
	 */
	private function is_final_placement( $request ): bool {
		return is_object( $request )
			&& is_callable( array( $request, 'get_method' ) )
			&& 'POST' === (string) $request->get_method();
	}

	/**
	 * Extract a valid HTTP status (>= 400) from a client `WP_Error`, defaulting to 400.
	 *
	 * @param \WP_Error $error The error.
	 * @return int
	 */
	private function error_status( \WP_Error $error ): int {
		$data   = $error->get_error_data();
		$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 400;

		return $status >= 400 ? $status : 400;
	}
}
