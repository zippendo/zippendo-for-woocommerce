<?php
/**
 * Canonical Zippendo order-meta writer.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Orders;

use Zippendo\WooCommerce\Checkout\SessionStore;

defined( 'ABSPATH' ) || exit;

/**
 * The single funnel that stamps the canonical Zippendo meta onto an order. Both the classic
 * checkout ({@see \Zippendo\WooCommerce\Checkout\ClassicCheckout}) and the later Blocks phase call
 * this same {@see write()} so the server-side order sync reads ONE frozen contract regardless of
 * which checkout the shopper used.
 *
 * Frozen contract (parsed verbatim by the backend — see `packages/woocommerce/src/checkout-meta.ts`):
 * - `_zippendo_rate_id`         — the BARE rate id `{carrierSlug}:{productId}:{ruleId}` (the WC
 *                                 `zippendo:{instance_id}:` prefix stripped). Written for EVERY
 *                                 Zippendo-shipped order.
 * - `_zippendo_plugin_version`  — the plugin version. Written for EVERY Zippendo-shipped order.
 * - `_zippendo_service_point_id`— the chosen point id. Service-point rates only.
 * - `_zippendo_service_point`   — JSON `{id,name,address1,address2?,postalCode,city,countryCode,lat?,lng?}`.
 *                                 Service-point rates only.
 *
 * Getting the bare rate id wrong silently breaks shipment creation server-side, so the stripping is
 * the single most load-bearing line here. Meta is written via order CRUD (`update_meta_data`), which
 * is HPOS-safe, never raw postmeta. This runs on `woocommerce_checkout_create_order`, before WC's own
 * `$order->save()`, so we deliberately do NOT save the order ourselves.
 */
final class OrderMeta {

	/**
	 * Canonical order-meta keys (mirror `ZIPPENDO_META_KEYS` in the backend reader).
	 */
	public const META_RATE_ID          = '_zippendo_rate_id';
	public const META_SERVICE_POINT_ID = '_zippendo_service_point_id';
	public const META_SERVICE_POINT    = '_zippendo_service_point';
	public const META_PLUGIN_VERSION   = '_zippendo_plugin_version';

	/**
	 * Shipping order-item meta keys WooCommerce copies over from the shipping rate.
	 */
	private const ITEM_RATE_ID          = 'zippendo_rate_id';
	private const ITEM_IS_SERVICE_POINT = 'zippendo_is_service_point';

	/**
	 * Session store the chosen pickup point is read from. Injectable for tests.
	 *
	 * @var SessionStore
	 */
	private SessionStore $session_store;

	/**
	 * Constructor.
	 *
	 * @param SessionStore|null $session_store Optional store override (tests); defaults to a new one.
	 */
	public function __construct( ?SessionStore $session_store = null ) {
		$this->session_store = $session_store ?? new SessionStore();
	}

	/**
	 * Stamp the canonical Zippendo meta onto an order.
	 *
	 * Finds the order's Zippendo shipping line (order item type `shipping` whose `method_id` is
	 * `zippendo` and which carries the `zippendo_rate_id` meta WooCommerce copies from the rate). A
	 * fallback rate carries no `zippendo_rate_id`, so an order shipped by the flat fallback is
	 * correctly treated as "not a Zippendo rate" and nothing is written.
	 *
	 * @param \WC_Order $order The order being created.
	 * @return void
	 */
	public function write( \WC_Order $order ): void {
		$item = $this->find_zippendo_shipping_item( $order );
		if ( null === $item ) {
			return;
		}

		$bare_rate_id = self::bare_rate_id( (string) $item->get_meta( self::ITEM_RATE_ID ) );
		if ( '' === $bare_rate_id ) {
			return;
		}

		// Written for EVERY Zippendo-shipped order, service point or not.
		$order->update_meta_data( self::META_RATE_ID, $bare_rate_id );
		$order->update_meta_data( self::META_PLUGIN_VERSION, $this->plugin_version() );

		if ( 'yes' !== (string) $item->get_meta( self::ITEM_IS_SERVICE_POINT ) ) {
			return;
		}

		// Service-point rate: the checkout validator guarantees a matching selection exists by now.
		$selection = $this->session_store->get_selected_point();
		if ( null === $selection || $selection['rateId'] !== $bare_rate_id ) {
			return;
		}

		$point = $selection['point'];
		$id    = isset( $point['id'] ) ? (string) $point['id'] : '';
		if ( '' === $id ) {
			return;
		}

		$order->update_meta_data( self::META_SERVICE_POINT_ID, $id );
		$order->update_meta_data( self::META_SERVICE_POINT, (string) wp_json_encode( self::canonical_point( $point ) ) );
	}

	/**
	 * The bare rate id of the order's Zippendo SERVICE-POINT shipping line, or null when the order is
	 * not shipped by a Zippendo service-point rate (no zippendo line, a home-delivery rate, or the flat
	 * fallback). The Blocks Store API order gate uses this to decide whether a pickup point is required
	 * for the order being placed — the reliable, order-derived counterpart to
	 * {@see \Zippendo\WooCommerce\Checkout\ServicePointSelection::chosen_service_point_rate_id()}
	 * (which reads the live cart session for the block's display state).
	 *
	 * @param \WC_Order $order The order.
	 * @return string|null
	 */
	public function service_point_rate_id( \WC_Order $order ): ?string {
		$item = $this->find_zippendo_shipping_item( $order );
		if ( null === $item ) {
			return null;
		}

		if ( 'yes' !== (string) $item->get_meta( self::ITEM_IS_SERVICE_POINT ) ) {
			return null;
		}

		$bare_rate_id = self::bare_rate_id( (string) $item->get_meta( self::ITEM_RATE_ID ) );

		return '' === $bare_rate_id ? null : $bare_rate_id;
	}

	/**
	 * Strip the `zippendo:{instance_id}:` prefix a WooCommerce rate id carries, yielding the bare
	 * Zippendo rate id. A value that is already bare (no such prefix) is returned unchanged, so this
	 * is safe to apply defensively wherever the rate id originates.
	 *
	 * `zippendo:3:postnord:home:rule1` → `postnord:home:rule1`.
	 *
	 * @param string $rate_id A WooCommerce (prefixed) or already-bare Zippendo rate id.
	 * @return string
	 */
	public static function bare_rate_id( string $rate_id ): string {
		if ( 1 === preg_match( '/^zippendo:\d+:(.+)$/', $rate_id, $matches ) ) {
			return $matches[1];
		}

		return $rate_id;
	}

	/**
	 * Project a stored point onto the exact canonical `_zippendo_service_point` field set. Ephemeral
	 * display fields (distance, opening hours) are intentionally dropped.
	 *
	 * @param array<string, mixed> $point The stored (normalized) point.
	 * @return array<string, mixed>
	 */
	public static function canonical_point( array $point ): array {
		$canonical = array(
			'id'          => isset( $point['id'] ) ? (string) $point['id'] : '',
			'name'        => isset( $point['name'] ) ? (string) $point['name'] : '',
			'address1'    => isset( $point['address1'] ) ? (string) $point['address1'] : '',
			'postalCode'  => isset( $point['postalCode'] ) ? (string) $point['postalCode'] : '',
			'city'        => isset( $point['city'] ) ? (string) $point['city'] : '',
			'countryCode' => isset( $point['countryCode'] ) ? (string) $point['countryCode'] : '',
		);

		if ( isset( $point['address2'] ) && '' !== (string) $point['address2'] ) {
			$canonical['address2'] = (string) $point['address2'];
		}
		if ( isset( $point['lat'] ) && is_numeric( $point['lat'] ) ) {
			$canonical['lat'] = (float) $point['lat'];
		}
		if ( isset( $point['lng'] ) && is_numeric( $point['lng'] ) ) {
			$canonical['lng'] = (float) $point['lng'];
		}

		return $canonical;
	}

	/**
	 * Find the order's Zippendo shipping line, or null when the order was not shipped by a Zippendo
	 * rate (no zippendo shipping item, or only the flat fallback).
	 *
	 * @param \WC_Order $order The order.
	 * @return \WC_Order_Item_Shipping|null
	 */
	private function find_zippendo_shipping_item( \WC_Order $order ): ?object {
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! is_object( $item ) || ! is_callable( array( $item, 'get_method_id' ) ) ) {
				continue;
			}
			if ( 'zippendo' !== (string) $item->get_method_id() ) {
				continue;
			}
			if ( '' === (string) $item->get_meta( self::ITEM_RATE_ID ) ) {
				continue;
			}

			return $item;
		}

		return null;
	}

	/**
	 * The plugin version to stamp, or '' when the constant is unavailable (test context).
	 *
	 * @return string
	 */
	private function plugin_version(): string {
		return defined( 'ZIPPENDO_WC_VERSION' ) ? (string) ZIPPENDO_WC_VERSION : '';
	}
}
