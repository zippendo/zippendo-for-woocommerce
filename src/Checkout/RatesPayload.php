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
 * The shipping method (rating the cart, snapshotting the response into the session) and
 * {@see ServicePointSelection} (recomputing the hash to decide whether that snapshot is still fresh)
 * both go through this one class: if the two ever built different payloads, the staleness check would
 * silently serve stale pickup points.
 *
 * The hash is payload-only, not keyed by the checkout key like the
 * {@see \Zippendo\WooCommerce\Api\RatesCache} transient key, because its only job is to detect that
 * the cart/destination the rates were quoted for still matches the current one. A cart that gains a
 * payload field in a plugin update hashes differently, so its open checkout's snapshot reads as stale
 * once and is refetched.
 */
final class RatesPayload {

	/**
	 * Build the frozen `{destination, cart}` rates payload from a WooCommerce package.
	 *
	 * Mapping:
	 * - `destination` ← `$package['destination']` (`country`→`countryCode`, `postcode`→`postalCode`,
	 *   optional `city`, `address_1`/`address`→`address1`).
	 * - `cart.subtotalCents` = Σ per-line `line_total` × 100 (ex-tax line totals, WooCommerce's own
	 *   `contents_cost` basis).
	 * - `cart.totalWeightGrams` = Σ (per-unit grams × qty). Per-unit grams come *only* from
	 *   `wc_get_weight( $weight, 'g' )`; a product with no weight contributes 0g and omits `grams`
	 *   (we do not fabricate a weight).
	 * - per-item `priceCents` = round( line-cents / qty ) so items reconcile with `subtotalCents`.
	 * - per-item `lengthCm`/`widthCm`/`heightCm` = per-unit `wc_get_dimension( $side, 'cm' )`, each side
	 *   sent when it is above 0 cm. How a partial size is rated is the API's decision, not the plugin's:
	 *   one known side too long already proves an item does not fit, and stores only update the plugin
	 *   slowly.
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

			$sku = self::product_field( $product, 'get_sku' );
			if ( '' !== $sku ) {
				$mapped['sku'] = $sku;
			}

			$mapped['priceCents'] = (int) round( $line_cents / $quantity );

			$grams_per_unit = 0;
			$raw_weight     = self::product_field( $product, 'get_weight' );
			if ( '' !== $raw_weight ) {
				$grams_per_unit  = (int) round( wc_get_weight( (float) $raw_weight, 'g' ) );
				$mapped['grams'] = $grams_per_unit;
			}
			$total_grams += $grams_per_unit * $quantity;

			$mapped = array_merge( $mapped, self::dimensions_cm( $product ) );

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
	 * A product's per-unit sides as `lengthCm`/`widthCm`/`heightCm`, leaving out each side that is blank
	 * or not above 0 cm.
	 *
	 * @param object|null $product Cart line product.
	 * @return array<string, float>
	 */
	private static function dimensions_cm( ?object $product ): array {
		$sides = array(
			'lengthCm' => 'get_length',
			'widthCm'  => 'get_width',
			'heightCm' => 'get_height',
		);
		$size  = array();
		foreach ( $sides as $key => $getter ) {
			$raw = self::product_field( $product, $getter );
			if ( '' === $raw ) {
				continue;
			}
			// Checked after rounding: a side under 0.005 cm would be sent as 0, which says nothing about size.
			$cm = round( wc_get_dimension( (float) $raw, 'cm' ), 2 );
			if ( $cm > 0 ) {
				$size[ $key ] = $cm;
			}
		}
		return $size;
	}

	/**
	 * A product getter's value as a string, '' when the product or the getter is missing.
	 *
	 * @param object|null $product Cart line product.
	 * @param string      $getter  Getter name, e.g. `get_weight`.
	 * @return string
	 */
	private static function product_field( ?object $product, string $getter ): string {
		if ( null === $product || ! is_callable( array( $product, $getter ) ) ) {
			return '';
		}
		return (string) $product->$getter();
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
