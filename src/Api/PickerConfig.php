<?php
/**
 * The service point picker's map key and carrier pins, from Zippendo, cached.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Api;

use Zippendo\WooCommerce\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads {@see CheckoutApiClientInterface::picker()} through a transient: the merchant's own Google Maps key, when
 * they saved one in Zippendo, and one pin image per carrier. An answer is kept for 10 minutes; a failure, or an answer
 * Zippendo sent without some pins (`pinsComplete` false, as right after it restarts), for 60 seconds, so the store asks
 * for them again. Kept under a hash of the checkout key, so a new key never reads an answer given to another. Fails
 * open: no checkout key, a failed, slow or unreadable answer gives no map and no pin, and the picker lists the points
 * as before. Only PNG data URIs pass as pins, so the shopper's browser loads no image from Zippendo.
 */
final class PickerConfig {

	/**
	 * Transient name prefix, followed by the SHA-256 of the checkout key.
	 *
	 * @var string
	 */
	private const TRANSIENT_PREFIX = 'zippendo_picker_';

	/**
	 * Seconds an answer is kept: a key the merchant removes in Zippendo stops showing the map within this.
	 *
	 * @var int
	 */
	private const TTL = 600;

	/**
	 * Seconds a failure or an answer without some pins is kept, so a slow or failing Zippendo costs at most one wait a
	 * minute.
	 *
	 * @var int
	 */
	private const FAILURE_TTL = 60;

	/**
	 * Stored instead of an answer while a failure is remembered.
	 *
	 * @var string
	 */
	private const FAILED = '__zippendo_failed__';

	/**
	 * A pin is a base64 PNG data URI and nothing else.
	 *
	 * @var string
	 */
	private const PIN_PATTERN = '#^data:image/png;base64,[A-Za-z0-9+/]++={0,2}\z#';

	/**
	 * The API client. Constructor-injectable for tests.
	 *
	 * @var CheckoutApiClientInterface
	 */
	private CheckoutApiClientInterface $client;

	/**
	 * Constructor.
	 *
	 * @param CheckoutApiClientInterface|null $client Optional client override (tests).
	 */
	public function __construct( ?CheckoutApiClientInterface $client = null ) {
		$this->client = $client ?? new Client();
	}

	/**
	 * The map and the carrier pin for one rate; the carrier is the first part of the bare rate id.
	 *
	 * @param string $rate_id The bare rate id, `{carrierSlug}:{productId}:{ruleId}`.
	 * @return array{map: array{googleMapsApiKey: string}|null, pin: string|null}
	 */
	public function for_rate( string $rate_id ): array {
		$config = $this->config();
		$slug   = strstr( $rate_id, ':', true );

		return array(
			'map' => $config['map'],
			'pin' => false === $slug ? null : ( $config['pins'][ $slug ] ?? null ),
		);
	}

	/**
	 * The cached answer, or Zippendo's, or none.
	 *
	 * @return array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>, pinsComplete: bool}
	 */
	private function config(): array {
		$none         = array(
			'map'          => null,
			'pins'         => array(),
			'pinsComplete' => true,
		);
		$checkout_key = (string) get_option( Settings::OPTION_CHECKOUT_KEY, '' );
		if ( '' === $checkout_key ) {
			return $none;
		}

		$name   = self::TRANSIENT_PREFIX . hash( 'sha256', $checkout_key );
		$stored = get_transient( $name );
		if ( self::FAILED === $stored ) {
			return $none;
		}
		$cached = $this->parse( $stored );
		if ( null !== $cached ) {
			return $cached;
		}

		$answer = $this->client->picker();
		$parsed = is_wp_error( $answer ) ? null : $this->parse( $answer );
		if ( null === $parsed ) {
			set_transient( $name, self::FAILED, self::FAILURE_TTL );

			return $none;
		}
		set_transient( $name, $parsed, $parsed['pinsComplete'] ? self::TTL : self::FAILURE_TTL );

		return $parsed;
	}

	/**
	 * Read `{map: {googleMapsApiKey} | null, pins: {slug: dataUri}, pinsComplete?: bool}`, dropping pins that are not
	 * PNG data URIs. A missing `pinsComplete` (an API or a stored copy that predates it) reads as true.
	 *
	 * @param mixed $answer Zippendo's answer, or the stored copy of it.
	 * @return array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>, pinsComplete: bool}|null Null for anything else.
	 */
	private function parse( $answer ): ?array {
		if ( ! is_array( $answer ) || ! array_key_exists( 'map', $answer ) || ! isset( $answer['pins'] ) || ! is_array( $answer['pins'] ) ) {
			return null;
		}
		$pins_complete = $answer['pinsComplete'] ?? true;
		if ( ! is_bool( $pins_complete ) ) {
			return null;
		}
		$map = $answer['map'];
		if ( null !== $map && ! is_array( $map ) ) {
			return null;
		}

		$map_key = is_array( $map ) && isset( $map['googleMapsApiKey'] ) && is_string( $map['googleMapsApiKey'] )
			? trim( $map['googleMapsApiKey'] )
			: '';

		$pins = array();
		foreach ( $answer['pins'] as $slug => $pin ) {
			if ( is_string( $slug ) && is_string( $pin ) && 1 === preg_match( self::PIN_PATTERN, $pin ) ) {
				$pins[ $slug ] = $pin;
			}
		}

		return array(
			'map'          => '' === $map_key ? null : array( 'googleMapsApiKey' => $map_key ),
			'pins'         => $pins,
			'pinsComplete' => $pins_complete,
		);
	}
}
