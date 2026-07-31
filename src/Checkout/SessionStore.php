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
 * postcode no longer matches the postcode the point was selected for. A shopper who picks a point,
 * then edits their postcode, must not have the stale (now-wrong-area) point silently persisted onto
 * their order — they are forced to re-pick for the new destination. The rateId is stored alongside
 * so the checkout validator can reject a selection that belongs to a DIFFERENT rate than the one
 * currently chosen.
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
	 * Return the stored selection, or null when there is none OR the current customer postcode no
	 * longer matches the one the point was selected for (self-invalidation).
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

		// Self-invalidate the moment the shopper's current postcode diverges from the one the point
		// was chosen for — a point near the old address must never ride along to a new destination.
		$current = $this->current_postcode();
		if ( '' !== $current && $this->normalize_postcode( (string) $stored['postcode'] ) !== $this->normalize_postcode( $current ) ) {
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
	 * @return void
	 */
	public function set_selected_point( array $point, string $rate_id, string $postcode ): void {
		$session = $this->wc_session();
		if ( null === $session || ! is_callable( array( $session, 'set' ) ) ) {
			return;
		}

		$session->set(
			self::SESSION_KEY,
			array(
				'point'    => $point,
				'rateId'   => $rate_id,
				'postcode' => $postcode,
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
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}

		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->customer ) || ! is_object( $wc->customer ) || ! is_callable( array( $wc->customer, 'get_shipping_postcode' ) ) ) {
			return '';
		}

		return (string) $wc->customer->get_shipping_postcode();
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
