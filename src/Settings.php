<?php
/**
 * WooCommerce → Settings → Shipping → Zippendo section.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the "Zippendo" section under WooCommerce → Settings → Shipping, its fields, the
 * save-time handling `WC_Admin_Settings::save_fields()` can't express (the decimal fallback
 * cost), and the admin JS that powers the "Test connection" button.
 */
final class Settings {

	/**
	 * Section id shown in the shipping tab's sub-navigation and used to scope the settings
	 * filter (`woocommerce_get_settings_shipping` is called once per section).
	 *
	 * @var string
	 */
	public const SECTION_ID = 'zippendo';

	/**
	 * Option: the Zippendo checkout API key (`zck_...`), never sent to the browser.
	 *
	 * @var string
	 */
	public const OPTION_CHECKOUT_KEY = 'zippendo_checkout_key';

	/**
	 * Option: whether the flat fallback rate is offered when Zippendo can't be reached.
	 *
	 * @var string
	 */
	public const OPTION_FALLBACK_ENABLED = 'zippendo_fallback_enabled';

	/**
	 * Option: the fallback rate's shopper-facing label.
	 *
	 * @var string
	 */
	public const OPTION_FALLBACK_LABEL = 'zippendo_fallback_label';

	/**
	 * Option: the fallback rate's cost, as a decimal string (e.g. "39.00").
	 *
	 * @var string
	 */
	public const OPTION_FALLBACK_COST = 'zippendo_fallback_cost';

	/**
	 * Option: verbose request/response logging toggle.
	 *
	 * @var string
	 */
	public const OPTION_DEBUG = 'zippendo_debug';

	/**
	 * Option: dev/staging override for the Zippendo API base URL. Hidden — not rendered on this
	 * settings screen; set directly (e.g. `wp option update zippendo_api_base ...`) for wp-env
	 * or other non-production environments. See {@see Api\Client} for the full precedence order.
	 *
	 * @var string
	 */
	public const OPTION_API_BASE = 'zippendo_api_base';

	/**
	 * Custom field id for the "Test connection" button row (not a real option — its `id` is
	 * never saved, see `is_option` in {@see Settings::settings_fields()}).
	 *
	 * @var string
	 */
	private const FIELD_TEST_CONNECTION = 'zippendo_test_connection';

	/**
	 * Wire up every hook this settings screen needs. Call once, e.g. from `Plugin::register_hooks()`.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_sections_shipping', array( $this, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_shipping', array( $this, 'filter_settings' ), 10, 2 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . self::OPTION_FALLBACK_COST, array( $this, 'sanitize_fallback_cost' ), 10, 3 );
		add_action( 'woocommerce_admin_field_' . self::FIELD_TEST_CONNECTION, array( $this, 'render_test_connection_field' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_enqueue_admin_assets' ) );
	}

	/**
	 * Add the "Zippendo" entry to the Shipping tab's section sub-navigation.
	 *
	 * @param array $sections Existing sections, keyed by section id.
	 * @return array
	 */
	public function add_section( array $sections ): array {
		$sections[ self::SECTION_ID ] = __( 'Zippendo', 'zippendo-for-woocommerce' );

		return $sections;
	}

	/**
	 * Supply our fields when the Zippendo section is being rendered/saved; pass every other
	 * section's settings through untouched (this filter fires once per shipping section).
	 *
	 * @param array  $settings   Existing settings for the current section.
	 * @param string $section_id The section currently being requested.
	 * @return array
	 */
	public function filter_settings( array $settings, string $section_id ): array {
		if ( self::SECTION_ID !== $section_id ) {
			return $settings;
		}

		return $this->settings_fields();
	}

	/**
	 * The Zippendo section's field definitions, in `WC_Admin_Settings` array format.
	 *
	 * @return array
	 */
	private function settings_fields(): array {
		return array(
			array(
				'title' => __( 'Zippendo', 'zippendo-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'zippendo_settings_title',
				'desc'  => __(
					'Connect your store to Zippendo for live shipping rates and service point selection at checkout.',
					'zippendo-for-woocommerce'
				),
			),
			array(
				'title'    => __( 'Checkout API key', 'zippendo-for-woocommerce' ),
				'desc_tip' => __(
					'Paste the checkout token from Zippendo. To get one, open your WooCommerce webshop under Order channels in Zippendo and click Generate token on the Orders & checkout tab.',
					'zippendo-for-woocommerce'
				),
				'id'       => self::OPTION_CHECKOUT_KEY,
				'type'     => 'password',
				'default'  => '',
				'css'      => 'min-width: 350px;',
			),
			array(
				'title'     => __( 'Connection', 'zippendo-for-woocommerce' ),
				'type'      => self::FIELD_TEST_CONNECTION,
				'id'        => self::FIELD_TEST_CONNECTION,
				// Display-only row (a button, not an input) — `is_option => false` tells
				// `WC_Admin_Settings::save_fields()` to skip it entirely rather than saving a
				// bogus `zippendo_test_connection` option on every settings save.
				'is_option' => false,
			),
			array(
				'title'         => __( 'Fallback rate', 'zippendo-for-woocommerce' ),
				'desc'          => __( 'Show one shipping method at a fixed price when Zippendo\'s shipping rates can\'t be loaded, so your customers can still check out.', 'zippendo-for-woocommerce' ),
				'id'            => self::OPTION_FALLBACK_ENABLED,
				'type'          => 'checkbox',
				'default'       => 'no',
				'checkboxgroup' => 'start',
			),
			array(
				'desc_tip' => __( 'The name your customers see for this rate at checkout. Leave it empty to show "Shipping".', 'zippendo-for-woocommerce' ),
				'title'    => __( 'Fallback rate label', 'zippendo-for-woocommerce' ),
				'id'       => self::OPTION_FALLBACK_LABEL,
				'type'     => 'text',
				'default'  => __( 'Shipping', 'zippendo-for-woocommerce' ),
			),
			array(
				'desc_tip'          => __( 'Flat cost charged for the fallback rate, in the store currency.', 'zippendo-for-woocommerce' ),
				'title'             => __( 'Fallback rate cost', 'zippendo-for-woocommerce' ),
				'id'                => self::OPTION_FALLBACK_COST,
				'type'              => 'text',
				'default'           => '0',
				'custom_attributes' => array( 'inputmode' => 'decimal' ),
			),
			array(
				'title'    => __( 'Debug logging', 'zippendo-for-woocommerce' ),
				'desc'     => __( 'Log detailed API request/response summaries to the WooCommerce status log.', 'zippendo-for-woocommerce' ),
				'desc_tip' => __( 'Your checkout key is never written to the log, regardless of this setting.', 'zippendo-for-woocommerce' ),
				'id'       => self::OPTION_DEBUG,
				'type'     => 'checkbox',
				'default'  => 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zippendo_settings_end',
			),
		);
	}

	/**
	 * Render the "Test connection" field row. Hooked to `woocommerce_admin_field_{$type}` for
	 * our custom field type — WooCommerce's generic settings renderer dispatches unknown field
	 * types to `do_action( "woocommerce_admin_field_{$value['type']}", $value )`.
	 *
	 * @param array $field The field definition from {@see Settings::settings_fields()}.
	 * @return void
	 */
	public function render_test_connection_field( array $field ): void {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="zippendo-test-connection">
					<?php echo esc_html( $field['title'] ?? __( 'Connection', 'zippendo-for-woocommerce' ) ); ?>
				</label>
			</th>
			<td class="forminp">
				<button type="button" class="button" id="zippendo-test-connection">
					<?php esc_html_e( 'Test connection', 'zippendo-for-woocommerce' ); ?>
				</button>
				<span id="zippendo-test-connection-result" class="zippendo-test-connection-result" aria-live="polite"></span>
				<p class="description">
					<?php esc_html_e( 'Save your checkout key, then test the connection.', 'zippendo-for-woocommerce' ); ?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Normalizes the fallback cost to a decimal string (e.g. "39,90" → "39.90") on save.
	 *
	 * Hooked to `woocommerce_admin_settings_sanitize_option_{$option_name}` — the ONE hook
	 * `WC_Admin_Settings::save_fields()` applies to every option UNCONDITIONALLY, regardless of
	 * which settings section/tab is saving (`class-wc-admin-settings.php`, inside the per-field
	 * loop). This field is declared `type => 'text'`, so by the time this filter runs `$value`
	 * has already been through that type's base sanitizer (`wc_clean()`); this only adds the
	 * decimal normalization on top.
	 *
	 * Deliberately NOT hooked to `woocommerce_update_options_shipping_zippendo` — that action is
	 * only fired by `WC_Settings_Shipping::save()` for the `options`/`classes`/
	 * `fulfillment-providers` sections, or for a section matching a REGISTERED
	 * `WC_Shipping_Method` id. A plain settings section like ours (not a shipping method) falls
	 * into that method's `default` case, which calls `save_settings_for_current_section()` but
	 * never `do_update_options_action()` — so that action never fires for this section, and a
	 * callback registered on it would be silent dead code. Confirmed by reading WooCommerce
	 * 10.9.4's real `class-wc-settings-shipping.php::save()`.
	 *
	 * @param mixed $value     The value already sanitized by the field's base type (`wc_clean()`).
	 * @param array $option    The field definition (unused; part of the filter's fixed signature).
	 * @param mixed $raw_value The raw (unslashed) posted value, before any sanitization (unused;
	 *                         part of the filter's fixed signature).
	 * @return string
	 */
	public function sanitize_fallback_cost( $value, array $option, $raw_value ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $option/$raw_value are required by the filter's fixed 3-arg signature (registered with `10, 3`), even though this callback only needs $value.
		return wc_format_decimal( $value );
	}

	/**
	 * Enqueue the admin JS, only on WooCommerce → Settings → Shipping → Zippendo.
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public function maybe_enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook_suffix ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection, no state change.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection, no state change.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'shipping' !== $tab || self::SECTION_ID !== $section ) {
			return;
		}

		wp_enqueue_script(
			'zippendo-admin-settings',
			ZIPPENDO_WC_URL . 'assets/admin.js',
			array(),
			ZIPPENDO_WC_VERSION,
			true
		);

		wp_localize_script(
			'zippendo-admin-settings',
			'zippendoAdminSettings',
			array(
				'restUrl' => esc_url_raw( rest_url( 'zippendo/v1/connection-check' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'strings' => array(
					'testing' => __( 'Testing connection…', 'zippendo-for-woocommerce' ),
					// translators: %s is the connected organization's name.
					'success' => __( 'Connected to %s', 'zippendo-for-woocommerce' ),
					// translators: %s is the error message returned by Zippendo.
					'error'   => __( 'Connection failed: %s', 'zippendo-for-woocommerce' ),
				),
			)
		);
	}
}
