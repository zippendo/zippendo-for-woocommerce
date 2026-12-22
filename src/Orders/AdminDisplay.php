<?php
/**
 * Renders the chosen service point on the admin order screen, emails, and the thank-you page.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces the service point stored in `_zippendo_service_point` wherever a merchant or shopper looks
 * at the order:
 * - the admin order screen (below the shipping address),
 * - order emails (HTML and plain-text),
 * - the thank-you / order-received and my-account order-detail pages.
 *
 * The stored point is remote data, so the JSON is parsed defensively (nothing renders when it is
 * absent or malformed) and every rendered value is escaped. Labels are localized.
 */
final class AdminDisplay {

	/**
	 * Wire up the display hooks. Call once from the plugin bootstrap.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'render_admin' ) );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'render_email' ), 10, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_details' ) );
	}

	/**
	 * Admin order screen — below the shipping address box.
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public function render_admin( $order ): void {
		$point = $this->point_from_order( $order );
		if ( null === $point ) {
			return;
		}

		$this->render_html( $point );
	}

	/**
	 * Order emails (HTML + plain-text).
	 *
	 * @param \WC_Order $order         The order.
	 * @param bool      $sent_to_admin Whether the email is for the admin (unused; part of the hook signature).
	 * @param bool      $plain_text    Whether this is the plain-text email.
	 * @param mixed     $email         The email object (unused; part of the hook signature).
	 * @return void
	 */
	public function render_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $sent_to_admin/$email are part of the woocommerce_email_after_order_table signature.
		$point = $this->point_from_order( $order );
		if ( null === $point ) {
			return;
		}

		if ( $plain_text ) {
			$this->render_plain( $point );

			return;
		}

		$this->render_html( $point );
	}

	/**
	 * Thank-you / order-received and my-account order-detail pages.
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public function render_details( $order ): void {
		$point = $this->point_from_order( $order );
		if ( null === $point ) {
			return;
		}

		$this->render_html( $point );
	}

	/**
	 * Parse the `_zippendo_service_point` meta into an array, or null when absent/malformed.
	 *
	 * @param mixed $order The order (expected `WC_Order`, but validated defensively).
	 * @return array<string, mixed>|null
	 */
	private function point_from_order( $order ): ?array {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_meta' ) ) ) {
			return null;
		}

		$raw = $order->get_meta( OrderMeta::META_SERVICE_POINT );

		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
		} elseif ( is_array( $raw ) ) {
			$decoded = $raw;
		} else {
			return null;
		}

		if ( ! is_array( $decoded ) || empty( $decoded['id'] ) || empty( $decoded['name'] ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * The postal address lines of a point, in render order, non-empty only.
	 *
	 * @param array<string, mixed> $point The point.
	 * @return array<int, string>
	 */
	private function address_lines( array $point ): array {
		$lines = array();

		if ( ! empty( $point['address1'] ) ) {
			$lines[] = (string) $point['address1'];
		}
		if ( ! empty( $point['address2'] ) ) {
			$lines[] = (string) $point['address2'];
		}

		$city_line = trim( (string) ( $point['postalCode'] ?? '' ) . ' ' . (string) ( $point['city'] ?? '' ) );
		if ( '' !== $city_line ) {
			$lines[] = $city_line;
		}

		if ( ! empty( $point['countryCode'] ) ) {
			$lines[] = (string) $point['countryCode'];
		}

		return $lines;
	}

	/**
	 * Render the point as an escaped HTML block.
	 *
	 * @param array<string, mixed> $point The point.
	 * @return void
	 */
	private function render_html( array $point ): void {
		echo '<section class="zippendo-service-point-display">';
		echo '<h3>' . esc_html__( 'Service point', 'zippendo-for-woocommerce' ) . '</h3>';
		echo '<address><strong>' . esc_html( (string) $point['name'] ) . '</strong>';
		foreach ( $this->address_lines( $point ) as $line ) {
			echo '<br />' . esc_html( $line );
		}
		echo '</address></section>';
	}

	/**
	 * Render the point as escaped plain text (plain-text emails).
	 *
	 * @param array<string, mixed> $point The point.
	 * @return void
	 */
	private function render_plain( array $point ): void {
		echo "\n" . esc_html__( 'Service point', 'zippendo-for-woocommerce' ) . ":\n";
		echo esc_html( (string) $point['name'] ) . "\n";
		foreach ( $this->address_lines( $point ) as $line ) {
			echo esc_html( $line ) . "\n";
		}
	}
}
