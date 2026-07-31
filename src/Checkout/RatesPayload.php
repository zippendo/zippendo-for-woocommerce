<?php
/**
 * The frozen `{destination, cart}` rates payload, and its stable hash.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the frozen `{destination, cart}` checkout-rates payload from a WooCommerce shipping
 * package, and derives a stable, payload-only hash of it.
 *
 * This logic used to live inside {@see \Zippendo\WooCommerce\Shipping\ShippingMethod}. It was
 * extracted here so BOTH the shipping method (which builds the payload to rate the cart and to
 * snapshot the successful response into the session) AND the REST
 * {@see \Zippendo\WooCommerce\Rest\CheckoutController} (which must recompute the SAME hash from the
 * current cart to decide whether the P2 session snapshot is still fresh) can share ONE
 * implementation. If the two ever drifted, the controller's staleness check would silently serve
 * stale pickup points; keeping it in a single class makes that impossible.
 *
 * The hash is deliberately payload-only — it is NOT keyed by the checkout key (unlike the
 * {@see \Zippendo\WooCommerce\Api\RatesCache} transient key) — because its only job is to detect
 * that the cart/destination the rates were quoted for still matches the current cart/destination.
 */
final class RatesPayload {

	/**
	 * Build the frozen `{destination, cart}` rates payload from a WooCommerce package.
	 *
	 * Mapping decisions (see the task brief):
	 * - `destination` ← `$package['destination']` (`country`→`countryCode`, `postcode`→`postalCode`,
	 *   optional `city`, `address_1`/`address`→`address1`).
	 * - `cart.subtotalCents` = Σ per-line `line_total` × 100 (ex-tax line totals, WooCommerce's own
	 *   `contents_cost` basis).
	 * - `cart.totalWeightGrams` = Σ (per-unit grams × qty). Per-unit grams come *only* from
	 *   `wc_get_weight( $weight, 'g' )`; a product with no weight contributes 0g and omits `grams`
	 *   (we do not fabricate a weight).
	 * - per-item `priceCents` = round( line-cents / qty ) so items reconcile with `subtotalCents`.
	 *
	 * @param array $package Package array (`destination`, `contents`, …).
	 * @return array{destination: array<string, string>, cart: array<string, mixed>}
	 */
	public static function build( array $package ): array {
		$source = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();

		$destination = array(
			'countryCode' => (string) ( $source['country'] ?? '' ),
			'postalCode'  => (string) ( $source['postcode'] ?? '' ),
		);

		$city = trim( (string) ( $source['city'] ?? '' ) );
		if ( '' !== $city ) {
			$destination['city'] = $city;
		}

		$address1 = trim( (string) ( $source['address_1'] ?? ( $source['address'] ?? '' ) ) );
		if ( '' !== $address1 ) {
			$destination['address1'] = $address1;
		}

		$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		$items          = array();
		$subtotal_cents = 0;
		$total_grams    = 0;
		$total_quantity = 0;

		foreach ( $contents as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$quantity = isset( $item['quantity'] ) ? (int) $item['quantity'] : 0;
			if ( $quantity <= 0 ) {
				continue;
			}
			$total_quantity += $quantity;

			$line_cents      = (int) round( ( isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0 ) * 100 );
			$subtotal_cents += $line_cents;

			$product = isset( $item['data'] ) && is_object( $item['data'] ) ? $item['data'] : null;

			$mapped = array( 'quantity' => $quantity );

			$sku = ( $product && is_callable( array( $product, 'get_sku' ) ) ) ? (string) $product->get_sku() : '';
			if ( '' !== $sku ) {
				$mapped['sku'] = $sku;
			}

			// Per-unit price (ex-tax), derived from the line total so Σ(priceCents×qty) ≈ subtotalCents.
			$mapped['priceCents'] = (int) round( $line_cents / $quantity );

			// Per-unit weight via wc_get_weight ONLY. A product with no weight contributes 0g and
			// omits `grams` entirely (do not fabricate a weight).
			$grams_per_unit = 0;
			$raw_weight     = ( $product && is_callable( array( $product, 'get_weight' ) ) ) ? $product->get_weight() : '';
			if ( '' !== $raw_weight && null !== $raw_weight ) {
				$grams_per_unit  = (int) round( wc_get_weight( (float) $raw_weight, 'g' ) );
				$mapped['grams'] = $grams_per_unit;
			}
			$total_grams += $grams_per_unit * $quantity;

			$items[] = $mapped;
		}

		return array(
			'destination' => $destination,
			'cart'        => array(
				'currency'         => get_woocommerce_currency(),
				'subtotalCents'    => $subtotal_cents,
				'totalWeightGrams' => $total_grams,
				'totalQuantity'    => $total_quantity,
				'items'            => $items,
			),
		);
	}

	/**
	 * Derive the stable, payload-only hash used to snapshot a rates response and later detect that
	 * the current cart/destination still matches it.
	 *
	 * @param array $payload The `{destination, cart}` payload (typically from {@see self::build()}).
	 * @return string
	 */
	public static function hash( array $payload ): string {
		return md5( (string) wp_json_encode( $payload ) );
	}
}
