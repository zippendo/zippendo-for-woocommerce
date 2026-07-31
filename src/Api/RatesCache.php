<?php
/**
 * Transient cache for checkout rate lookups.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Api;

use Zippendo\WooCommerce\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Caches `Client::rates()` results in a WordPress transient, keyed by the request payload AND
 * the checkout key (so a key rotation, or a different store, never serves a stale cached quote).
 *
 * Also supports a short-lived "negative" cache entry so a checkout page that keeps re-requesting
 * rates while Zippendo is down doesn't hammer the API on every keystroke.
 */
final class RatesCache {

	/**
	 * Transient key prefix.
	 *
	 * @var string
	 */
	private const TRANSIENT_PREFIX = 'zippendo_rates_';

	/**
	 * Default cache TTL, in seconds (10 minutes). Overridable via the `zippendo_rates_cache_ttl`
	 * filter.
	 *
	 * @var int
	 */
	private const DEFAULT_TTL = 600;

	/**
	 * Negative-cache TTL, in seconds. Deliberately short and NOT filterable — a failed lookup
	 * should be retried soon, not for as long as a successful one is cached.
	 *
	 * @var int
	 */
	private const NEGATIVE_TTL = 60;

	/**
	 * Sentinel value stored for a negative-cache entry (a recent lookup failed).
	 *
	 * @var string
	 */
	private const NEGATIVE_MARKER = '__zippendo_negative__';

	/**
	 * Look up a cached result for the given payload.
	 *
	 * @param array $payload The `{destination, cart}` payload the rates were requested for.
	 * @return array|false|null An array of cached rates on a hit, `false` when the entry is a
	 *                          negative-cache marker (a recent lookup failed — the caller should
	 *                          skip calling the API again), or `null` on a real cache miss.
	 */
	public function get( array $payload ): array|false|null {
		$stored = get_transient( $this->key( $payload ) );

		if ( false === $stored ) {
			return null;
		}

		if ( self::NEGATIVE_MARKER === $stored ) {
			return false;
		}

		return is_array( $stored ) ? $stored : null;
	}

	/**
	 * Cache a successful rates result.
	 *
	 * @param array $payload The payload the rates were requested for.
	 * @param array $rates   The rates to cache (may legitimately be empty).
	 * @return void
	 */
	public function set( array $payload, array $rates ): void {
		set_transient( $this->key( $payload ), $rates, $this->ttl() );
	}

	/**
	 * Record that a lookup for this payload recently failed, so callers can skip re-querying the
	 * API for {@see RatesCache::NEGATIVE_TTL} seconds.
	 *
	 * @param array $payload The payload the failed lookup was for.
	 * @return void
	 */
	public function set_negative( array $payload ): void {
		set_transient( $this->key( $payload ), self::NEGATIVE_MARKER, self::NEGATIVE_TTL );
	}

	/**
	 * Derive the transient key for a payload. Includes the checkout key so cached rates never
	 * leak across a key rotation or a re-pointed store.
	 *
	 * @param array $payload The payload to key on.
	 * @return string
	 */
	private function key( array $payload ): string {
		$checkout_key = (string) get_option( Settings::OPTION_CHECKOUT_KEY, '' );

		return self::TRANSIENT_PREFIX . md5( wp_json_encode( $payload ) . $checkout_key );
	}

	/**
	 * The positive-cache TTL, in seconds.
	 *
	 * @return int
	 */
	private function ttl(): int {
		return (int) apply_filters( 'zippendo_rates_cache_ttl', self::DEFAULT_TTL );
	}
}
