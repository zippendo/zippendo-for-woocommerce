<?php
/**
 * Session-backed store for the shopper's chosen pickup point.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over `WC()->session` that persists the pickup point a shopper selected at checkout,
 * together with the rate it belongs to and the postcode it was selected for.
 *
 * Self-invalidation: {@see get_selected_point()} returns null when the CURRENT customer shipping
 * postcode or country no longer matches the one the point was selected for. A shopper who picks a
 * point, then edits their address, must not have the stale (now-wrong-area) point silently persisted
 * onto their order — they are forced to re-pick for the new destination. The country check is the
 * store's own: the picker clears the point too, but that request can be lost, and a postcode alone
 * does not tell Denmark from Norway. A selection stored by 0.2.0 has no country and is checked by
 * postcode only. The rateId is stored alongside so the checkout validator can reject a
 * selection that belongs to a DIFFERENT rate than the one currently chosen.
 *
 * Every method is guarded on `WC()->session` existing (REST/cron/CLI contexts may not have one);
 * with no session, {@see get_selected_point()} returns null and the mutators are no-ops.
 */
final class SessionStore {

	/**
	 * WC session key under which the selection record is stored.
	 *
	 * @var string
	 */
	public const SESSION_KEY = 'zippendo_selected_point';

	/**
	 * Return the stored selection, or null when there is none OR the current customer postcode or
	 * country no longer matches the one the point was selected for (self-invalidation).
	 *
	 * @return array{point: array<string, mixed>, rateId: string, postcode: string}|null
	 */
	public function get_selected_point(): ?array {
		$session = $this->wc_session();
		if ( null === $session ) {
			return null;
		}

		$stored = $session->get( self::SESSION_KEY );
		if ( ! is_array( $stored ) || ! isset( $stored['point'], $stored['rateId'], $stored['postcode'] ) || ! is_array( $stored['point'] ) ) {
			return null;
		}

		$current = $this->current_postcode();
		if ( '' !== $current && $this->normalize_postcode( (string) $stored['postcode'] ) !== $this->normalize_postcode( $current ) ) {
			return null;
		}

		$stored_country  = isset( $stored['countryCode'] ) ? strtoupper( (string) $stored['countryCode'] ) : '';
		$current_country = strtoupper( $this->current_country() );
		if ( '' !== $stored_country && '' !== $current_country && $stored_country !== $current_country ) {
			return null;
		}

		return array(
			'point'    => $stored['point'],
			'rateId'   => (string) $stored['rateId'],
			'postcode' => (string) $stored['postcode'],
		);
	}

	/**
	 * Persist a validated pickup point selection.
	 *
	 * @param array<string, mixed> $point    The full, server-validated point (canonical normalized shape).
	 * @param string               $rate_id  The BARE Zippendo rate id the point belongs to.
	 * @param string               $postcode The customer postcode the point was searched/selected for.
	 * @param string               $country  The customer country the point was selected for; '' when unknown.
	 * @return void
	 */
	public function set_selected_point( array $point, string $rate_id, string $postcode, string $country = '' ): void {
		$session = $this->wc_session();
		if ( null === $session || ! is_callable( array( $session, 'set' ) ) ) {
			return;
		}

		$session->set(
			self::SESSION_KEY,
			array(
				'point'       => $point,
				'rateId'      => $rate_id,
				'postcode'    => $postcode,
				'countryCode' => $country,
			)
		);
	}

	/**
	 * Clear any stored selection (e.g. once the order has been placed).
	 *
	 * @return void
	 */
	public function clear(): void {
		$session = $this->wc_session();
		if ( null === $session ) {
			return;
		}

		if ( is_callable( array( $session, 'set' ) ) ) {
			$session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * The current customer's shipping postcode, or '' when unavailable.
	 *
	 * @return string
	 */
	private function current_postcode(): string {
		return $this->customer_field( 'get_shipping_postcode' );
	}

	/**
	 * The current customer's shipping country, or '' when unavailable.
	 *
	 * @return string
	 */
	private function current_country(): string {
		return $this->customer_field( 'get_shipping_country' );
	}

	/**
	 * One shipping-address accessor of `WC()->customer`, or '' when there is no customer.
	 *
	 * @param string $getter Accessor name.
	 * @return string
	 */
	private function customer_field( string $getter ): string {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}

		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->customer ) || ! is_object( $wc->customer ) || ! is_callable( array( $wc->customer, $getter ) ) ) {
			return '';
		}

		return (string) $wc->customer->$getter();
	}

	/**
	 * Normalize a postcode for comparison (trim, strip spaces, upper-case).
	 *
	 * @param string $postcode Raw postcode.
	 * @return string
	 */
	private function normalize_postcode( string $postcode ): string {
		return strtoupper( str_replace( ' ', '', trim( $postcode ) ) );
	}

	/**
	 * The WC session object, or null when no session is available (REST/cron/CLI contexts).
	 *
	 * @return object|null
	 */
	private function wc_session(): ?object {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return null;
		}

		return $wc->session;
	}
}
