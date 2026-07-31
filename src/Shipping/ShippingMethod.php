<?php
/**
 * The Zippendo WooCommerce shipping method.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Shipping;

use Zippendo\WooCommerce\Api\CheckoutApiClientInterface;
use Zippendo\WooCommerce\Api\Client;
use Zippendo\WooCommerce\Api\RatesCache;
use Zippendo\WooCommerce\Checkout\RatesPayload;
use Zippendo\WooCommerce\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A zone-attachable `WC_Shipping_Method` that turns a shopper's cart + destination into live
 * Zippendo shipping rates at checkout.
 *
 * The full data flow, and the WooCommerce code path it rides on (verified against WooCommerce
 * 10.9.4's `WC_Shipping::calculate_shipping_for_package()` / `WC_Shipping_Zone::get_shipping_methods()`):
 *
 * 1. {@see \Zippendo\WooCommerce\Plugin} registers this class on the `woocommerce_shipping_methods`
 *    filter as `zippendo => ShippingMethod::class`. That entry is what lets WooCommerce (a) offer the
 *    method in the zones UI and (b) instantiate it *with an instance id* when it's attached to a zone
 *    (`new ShippingMethod( $instance_id )`) — WooCommerce only rates a `shipping-zones`-supporting
 *    method that has a non-zero instance id.
 * 2. At checkout WooCommerce calls {@see calculate_shipping()} with the package for the matched zone.
 *    We build the frozen `{destination, cart}` payload, consult {@see RatesCache}, and on a miss call
 *    {@see Client::rates()}. Each returned rate becomes a WooCommerce rate via `add_rate()`.
 * 3. On any failure (transport/auth/http/bad-response `WP_Error`, or a warm negative cache) we log and,
 *    if the merchant enabled it, offer a single flat fallback rate — never a fatal, never a notice.
 *
 * Hard rules honoured here (see the task brief): weight is converted *only* through `wc_get_weight()`;
 * money is integer cents via `round( x * 100 )`; `wc_add_notice()` is never called from this method
 * (it runs in cart + ajax contexts); and an API failure can never throw out of `calculate_shipping()`.
 */
final class ShippingMethod extends \WC_Shipping_Method {

	/**
	 * Unique method id — the key under which this method is registered on `woocommerce_shipping_methods`
	 * and the prefix of every rate id this method emits (`zippendo:{instance_id}:{rateId}`).
	 *
	 * @var string
	 */
	public const METHOD_ID = 'zippendo';

	/**
	 * WC session key under which the successful rates snapshot is stored for the droppoint selector
	 * (next phase). See {@see store_snapshot()} for the contract.
	 *
	 * @var string
	 */
	public const SESSION_SNAPSHOT_KEY = 'zippendo_rates_snapshot';

	/**
	 * Instance-setting key: an optional label prefix prepended to every Zippendo rate label.
	 *
	 * @var string
	 */
	private const OPTION_TITLE_PREFIX = 'title_prefix';

	/**
	 * `wc_get_logger()` source used for every log entry this method writes.
	 *
	 * @var string
	 */
	private const LOG_SOURCE = 'zippendo';

	/**
	 * Checkout API client. Lazily created ({@see client()}) unless injected for tests.
	 *
	 * @var CheckoutApiClientInterface|null
	 */
	private ?CheckoutApiClientInterface $client;

	/**
	 * Rates cache. Lazily created ({@see cache()}) unless injected for tests.
	 *
	 * @var RatesCache|null
	 */
	private ?RatesCache $cache;

	/**
	 * Constructor.
	 *
	 * WooCommerce constructs this method with a single `$instance_id` argument (0 for the un-attached
	 * "template" instance it registers globally, or the real instance id when it's attached to a zone).
	 * The two trailing parameters exist only so tests can inject doubles; in production they stay null
	 * and the real {@see Client}/{@see RatesCache} are created on first use.
	 *
	 * @param int                             $instance_id Zone instance id (0 when not zone-attached).
	 * @param CheckoutApiClientInterface|null $client      Optional client override (tests).
	 * @param RatesCache|null                 $cache       Optional cache override (tests).
	 */
	public function __construct( $instance_id = 0, ?CheckoutApiClientInterface $client = null, ?RatesCache $cache = null ) {
		parent::__construct( $instance_id );

		$this->id                 = self::METHOD_ID;
		$this->method_title       = __( 'Zippendo', 'zippendo-for-woocommerce' );
		$this->method_description = __(
			'Live shipping rates and pickup point selection from Zippendo. Set your checkout key in WooCommerce → Settings → Shipping → Zippendo, then add this method to a shipping zone.',
			'zippendo-for-woocommerce'
		);
		$this->supports           = array(
			'shipping-zones',
			'instance-settings',
			'instance-settings-modal',
		);

		$this->client = $client;
		$this->cache  = $cache;

		$this->init_instance_form_fields();

		// Matches the pattern of WooCommerce's own core methods so the global Shipping-settings save
		// path can persist instance settings. The zones modal saves via a direct
		// process_admin_options() call (WC_AJAX), so this is belt-and-suspenders, not the only path.
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Define the instance (per-zone) settings. Everything else is a global P1 setting; the only
	 * per-zone knob is an optional label prefix.
	 *
	 * @return void
	 */
	private function init_instance_form_fields(): void {
		$this->instance_form_fields = array(
			self::OPTION_TITLE_PREFIX => array(
				'title'       => __( 'Label prefix', 'zippendo-for-woocommerce' ),
				'type'        => 'text',
				'description' => __(
					'Optional text shown before each Zippendo rate label at checkout (e.g. your store name). Leave blank to show rate labels exactly as Zippendo returns them.',
					'zippendo-for-woocommerce'
				),
				'default'     => '',
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Calculate and register shipping rates for a package. WooCommerce's own stack calls this
	 * (`get_rates_for_package()` → `calculate_shipping()`); rates are added via `add_rate()`.
	 *
	 * Wrapped in a catch-all so no exception (or API hiccup) can ever escape into checkout — a failure
	 * degrades to the fallback rate (or no rate), never a fatal or a notice.
	 *
	 * @param array $package Package array (`destination`, `contents`, …).
	 * @return void
	 */
	public function calculate_shipping( $package = array() ) {
		try {
			$this->calculate_shipping_unguarded( is_array( $package ) ? $package : array() );
		} catch ( \Throwable $e ) {
			$this->log( 'error', 'Unexpected error while calculating Zippendo rates: ' . $e->getMessage() );
			// Deliberately swallow — a rating error must never break the checkout render.
		}
	}

	/**
	 * The real body of {@see calculate_shipping()}, minus the top-level exception guard.
	 *
	 * @param array $package Package array.
	 * @return void
	 */
	private function calculate_shipping_unguarded( array $package ): void {
		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$country     = isset( $destination['country'] ) ? trim( (string) $destination['country'] ) : '';
		$postcode    = isset( $destination['postcode'] ) ? trim( (string) $destination['postcode'] ) : '';

		// 1. Bail early — no rates, no fallback, no API call — until the shopper has a country + postcode.
		if ( '' === $country || '' === $postcode ) {
			return;
		}

		$payload = $this->build_payload( $package );
		$cache   = $this->cache();
		$cached  = $cache->get( $payload );

		// A real cache hit — including a legitimately-empty "no rates for this destination" result,
		// which is a success (no fallback), not a failure.
		if ( is_array( $cached ) ) {
			$this->handle_success( $payload, $cached, $package );

			return;
		}

		// Negative-cache hit: a recent lookup failed and hasn't cooled down — skip the API entirely.
		if ( false === $cached ) {
			$this->log( 'debug', 'Skipping Zippendo rate lookup — negative cache is still warm.' );
			$this->handle_failure( $package );

			return;
		}

		// Cache miss ($cached === null) → live lookup.
		$response = $this->client()->rates( $payload );

		if ( is_wp_error( $response ) ) {
			$cache->set_negative( $payload );
			$this->log(
				'warning',
				sprintf(
					'Zippendo rate lookup failed (%1$s): %2$s',
					$response->get_error_code(),
					$response->get_error_message()
				)
			);
			$this->handle_failure( $package );

			return;
		}

		$rates = isset( $response['rates'] ) && is_array( $response['rates'] ) ? $response['rates'] : array();
		$cache->set( $payload, $rates );
		$this->handle_success( $payload, $rates, $package );
	}

	/**
	 * Build the frozen `{destination, cart}` rates payload from a WooCommerce package.
	 *
	 * Delegates to the shared {@see RatesPayload::build()} so the shipping method and the REST
	 * controller's snapshot-staleness check build byte-identical payloads (and therefore identical
	 * hashes) from the same cart. See {@see RatesPayload} for the mapping decisions.
	 *
	 * @param array $package Package array.
	 * @return array{destination: array<string, string>, cart: array<string, mixed>}
	 */
	private function build_payload( array $package ): array {
		return RatesPayload::build( $package );
	}

	/**
	 * Map a successful set of Zippendo rates onto WooCommerce rates, and hand the raw response off to
	 * the WC session for the droppoint selector.
	 *
	 * A rate whose currency differs from the store currency is dropped (with a debug log) rather than
	 * shown at the wrong price; other rates are unaffected.
	 *
	 * @param array $payload The payload the rates were requested for (used for the snapshot hash).
	 * @param array $rates   The rates array (each element the frozen checkout-rate shape).
	 * @param array $package The package the rates belong to (passed to `add_rate()` for item meta).
	 * @return void
	 */
	private function handle_success( array $payload, array $rates, array $package ): void {
		// Store the full response (incl. embedded servicePoints) BEFORE mapping, so the selector has
		// it even for rate shapes we'd otherwise drop from the WooCommerce rate list.
		$this->store_snapshot( $payload, $rates );

		$currency = get_woocommerce_currency();
		$prefix   = trim( (string) $this->get_option( self::OPTION_TITLE_PREFIX, '' ) );

		foreach ( $rates as $rate ) {
			if ( ! $this->is_valid_rate( $rate ) ) {
				$this->log( 'debug', 'Skipping a malformed Zippendo rate (missing required fields).' );

				continue;
			}

			if ( (string) $rate['currency'] !== (string) $currency ) {
				$this->log(
					'debug',
					sprintf(
						'Dropping Zippendo rate %1$s: currency %2$s does not match store currency %3$s.',
						$rate['rateId'],
						$rate['currency'],
						$currency
					)
				);

				continue;
			}

			$label = (string) $rate['label'];
			if ( '' !== $prefix ) {
				$label = $prefix . ' ' . $label;
			}

			$this->add_rate(
				array(
					'id'        => 'zippendo:' . $this->instance_id . ':' . $rate['rateId'],
					'label'     => $label,
					// Tax-exclusive decimal amount from integer cents (float, so a whole-DKK price
					// like 3900 is 39.0, not 39). WooCommerce applies the shipping tax class on top
					// and runs wc_format_decimal on this internally.
					'cost'      => (float) $rate['priceCents'] / 100,
					'package'   => $package,
					'meta_data' => array(
						'zippendo_rate_id'          => (string) $rate['rateId'],
						'zippendo_is_service_point' => ! empty( $rate['isServicePoint'] ) ? 'yes' : 'no',
					),
				)
			);
		}
	}

	/**
	 * Handle a rate-lookup failure: offer the flat fallback rate when the merchant enabled it, or add
	 * nothing at all. Never a notice, never a fatal.
	 *
	 * @param array $package The package the (failed) lookup was for.
	 * @return void
	 */
	private function handle_failure( array $package ): void {
		if ( 'yes' !== get_option( Settings::OPTION_FALLBACK_ENABLED, 'no' ) ) {
			return;
		}

		$label = (string) get_option( Settings::OPTION_FALLBACK_LABEL, '' );
		if ( '' === $label ) {
			$label = __( 'Shipping', 'zippendo-for-woocommerce' );
		}

		// Cost through wc_format_decimal semantics (matches the P1 save-time normalization).
		$cost = wc_format_decimal( get_option( Settings::OPTION_FALLBACK_COST, '0' ) );
		if ( '' === $cost ) {
			$cost = '0';
		}

		$this->add_rate(
			array(
				'id'        => 'zippendo:' . $this->instance_id . ':fallback',
				'label'     => $label,
				'cost'      => $cost,
				'package'   => $package,
				'meta_data' => array(
					'zippendo_is_fallback' => 'yes',
				),
			)
		);

		$this->log( 'debug', 'Offered the Zippendo flat fallback rate.' );
	}

	/**
	 * Store the successful rates response in the WC session for the droppoint selector (next phase).
	 *
	 * Contract: `WC()->session->get( self::SESSION_SNAPSHOT_KEY )` returns
	 * `[ 'hash' => md5( json(payload) ), 'rates' => <full rates array incl. embedded servicePoints> ]`.
	 * The hash is payload-only (NOT keyed by the server-side checkout key, unlike the {@see RatesCache}
	 * transient key) so the front end can recompute it from the cart/destination and detect staleness.
	 * Guarded on `WC()->session` existence — REST/cron contexts may not have a session.
	 *
	 * @param array $payload The payload the rates were requested for.
	 * @param array $rates   The full rates array to snapshot.
	 * @return void
	 */
	private function store_snapshot( array $payload, array $rates ): void {
		$session = $this->wc_session();
		if ( null === $session || ! is_callable( array( $session, 'set' ) ) ) {
			return;
		}

		$session->set(
			self::SESSION_SNAPSHOT_KEY,
			array(
				'hash'  => $this->payload_hash( $payload ),
				'rates' => $rates,
			)
		);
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

	/**
	 * Payload hash for the session snapshot — payload-only (see {@see store_snapshot()}). Delegates
	 * to {@see RatesPayload::hash()} so the REST controller recomputes the identical hash.
	 *
	 * @param array $payload The payload to hash.
	 * @return string
	 */
	private function payload_hash( array $payload ): string {
		return RatesPayload::hash( $payload );
	}

	/**
	 * Whether a decoded rate element carries the required fields to be mapped to a WooCommerce rate.
	 *
	 * @param mixed $rate A single element of the rates array.
	 * @return bool
	 */
	private function is_valid_rate( $rate ): bool {
		return is_array( $rate )
			&& isset( $rate['rateId'], $rate['label'], $rate['priceCents'], $rate['currency'] )
			&& is_string( $rate['rateId'] ) && '' !== $rate['rateId']
			&& is_scalar( $rate['label'] )
			&& is_numeric( $rate['priceCents'] )
			&& is_string( $rate['currency'] ) && '' !== $rate['currency'];
	}

	/**
	 * The API client, created on first use.
	 *
	 * @return CheckoutApiClientInterface
	 */
	private function client(): CheckoutApiClientInterface {
		if ( null === $this->client ) {
			$this->client = new Client();
		}

		return $this->client;
	}

	/**
	 * The rates cache, created on first use.
	 *
	 * @return RatesCache
	 */
	private function cache(): RatesCache {
		if ( null === $this->cache ) {
			$this->cache = new RatesCache();
		}

		return $this->cache;
	}

	/**
	 * Log to the shared `zippendo` WooCommerce log source, if a logger is available.
	 *
	 * @param string $level   Log level (`error`, `warning`, `debug`, …).
	 * @param string $message Log message.
	 * @return void
	 */
	private function log( string $level, string $message ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();
		if ( is_object( $logger ) && is_callable( array( $logger, $level ) ) ) {
			$logger->{$level}( $message, array( 'source' => self::LOG_SOURCE ) );
		}
	}
}
