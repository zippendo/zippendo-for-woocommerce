<?php
/**
 * The service point picker's texts in the store's language.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * The texts the shared service point picker shows in both checkouts, by the key it asks for. The keys
 * and their English are the picker package's inline keys (`packages/service-point-picker/src/inline-strings.ts`);
 * `tests/unit/fixtures/picker-strings.json` pins them from both sides. Each text is a literal `__()` so
 * `wp i18n make-pot` finds it.
 */
final class PickerStrings {

	/**
	 * Every picker text, translated.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		// The picker picks the plural form by the buyer's language; one phrase reads right for every
		// count above one in each language the plugin ships, as in the Magento module.
		// translators: Read out after a search; {count} is the number of service points listed (2 or more). Keep {count} as it is.
		$several = __( '{count} service points found.', 'zippendo-for-woocommerce' );

		return array(
			'choose_point'              => __( 'Choose a service point', 'zippendo-for-woocommerce' ),
			// translators: Title of the window that lists the service points.
			'title'                     => __( 'Pickup at a service point', 'zippendo-for-woocommerce' ),
			// translators: Button that closes the service point window.
			'close'                     => __( 'Close', 'zippendo-for-woocommerce' ),
			// translators: Label before the name of the service point the shopper chose.
			'selected'                  => __( 'Service point:', 'zippendo-for-woocommerce' ),
			// translators: Button that opens the window to choose another service point.
			'change'                    => __( 'Change', 'zippendo-for-woocommerce' ),
			'search'                    => __( 'Find service points', 'zippendo-for-woocommerce' ),
			'searching'                 => __( 'Searching…', 'zippendo-for-woocommerce' ),
			'address_postcode_required' => __( 'Enter your postcode in the shipping address to see service points.', 'zippendo-for-woocommerce' ),
			'search_error'              => __( 'Service points could not be loaded. Try again.', 'zippendo-for-woocommerce' ),
			// translators: Read out after a search that found one service point; {count} is that number. Keep {count} as it is.
			'results_one'               => __( '{count} service point found.', 'zippendo-for-woocommerce' ),
			'results_few'               => $several,
			'results_many'              => $several,
			'results_other'             => $several,
			// translators: {postcode} is the shipping postcode the search used. Keep {postcode} as it is.
			'no_results'                => __( 'No service points found near {postcode}.', 'zippendo-for-woocommerce' ),
			'opening_hours'             => __( 'Opening hours', 'zippendo-for-woocommerce' ),
			// translators: In a service point's opening hours: the point is closed on that day.
			'closed'                    => __( 'Closed', 'zippendo-for-woocommerce' ),
			'choose'                    => __( 'Use this service point', 'zippendo-for-woocommerce' ),
			'saving'                    => __( 'Saving…', 'zippendo-for-woocommerce' ),
			'save_error'                => __( 'Your service point could not be saved. Try again.', 'zippendo-for-woocommerce' ),
			'unavailable'               => __( 'This service point is no longer available. Choose another one.', 'zippendo-for-woocommerce' ),
			'choose_again'              => __( 'Your shipping method or address changed. Choose a service point again.', 'zippendo-for-woocommerce' ),
			'saved'                     => __( 'Service point saved.', 'zippendo-for-woocommerce' ),
			'cancel'                    => __( 'Cancel', 'zippendo-for-woocommerce' ),
		);
	}
}
