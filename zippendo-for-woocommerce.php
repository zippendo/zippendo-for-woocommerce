<?php
/**
 * Plugin Name:       Zippendo for WooCommerce
 * Plugin URI:        https://zippendo.com/docs/order-channels/woocommerce-checkout-plugin
 * Description:       Live shipping rates and service point selection from Zippendo at WooCommerce checkout.
 * Version:           0.3.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Zippendo
 * Author URI:        https://zippendo.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zippendo-for-woocommerce
 * Domain Path:       /languages
 *
 * @package Zippendo\WooCommerce
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Zippendo\WooCommerce\Plugin;

defined( 'ABSPATH' ) || exit;

define( 'ZIPPENDO_WC_VERSION', '0.3.1' );
define( 'ZIPPENDO_WC_FILE', __FILE__ );
define( 'ZIPPENDO_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'ZIPPENDO_WC_URL', plugin_dir_url( __FILE__ ) );

// Autoload plugin classes (PSR-4): Zippendo\WooCommerce\Foo\Bar => src/Foo/Bar.php.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Zippendo\\WooCommerce\\';
		$length = strlen( $prefix );
		if ( 0 !== strncmp( $prefix, $class_name, $length ) ) {
			return;
		}
		$relative = substr( $class_name, $length );
		$path     = ZIPPENDO_WC_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

// Declare compatibility with WooCommerce HPOS (custom order tables) and the Cart/Checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', ZIPPENDO_WC_FILE, true );
			FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ZIPPENDO_WC_FILE, true );
		}
	}
);

/**
 * Load the bundled `languages/*.mo` translation.
 *
 * Since WP 6.7, `load_plugin_textdomain()` no longer eagerly loads the .mo file — it only registers
 * this plugin's `languages/` folder as a "custom path" on the `WP_Textdomain_Registry`, which the
 * just-in-time loader (`_load_textdomain_just_in_time()`, `wp-includes/l10n.php`) then consults the
 * first time a `__()`/`_e()` call for our domain actually runs. Confirmed against the vendored WP
 * 7.0.2 core in wp-env (`class-wp-textdomain-registry.php::get_paths_for_domain()`): the search
 * locations are always `WP_LANG_DIR/plugins` + `WP_LANG_DIR/themes` (the SITE-WIDE
 * `wp-content/languages/...`, populated by wp.org language packs) PLUS this plugin's own
 * `languages/` directory, but ONLY when `set_custom_path()` has been called for our domain.
 *
 * On WP 7.0.2 specifically, core's own `wp-settings.php` ALREADY does this for every active plugin
 * unconditionally — its "Load active plugins" loop (`wp-settings.php`, right after
 * `require_once ABSPATH . 'wp-admin/includes/plugin.php'`) reads each plugin's `Text Domain` +
 * `Domain Path` headers and calls `set_custom_path()` itself, with NO dependency on
 * `load_plugin_textdomain()` at all — traced live in wp-env via `wp_debug_backtrace_summary()`
 * inside `WP_Textdomain_Registry::set_custom_path()`, which showed the call originating from
 * `wp-settings.php` before any plugin code runs. That means on 7.0.2 alone, this call is technically
 * redundant. We keep it anyway, and still consider it REQUIRED, because:
 *  - This plugin declares `Requires at least: 6.5` — `WP_Textdomain_Registry` itself only exists
 *    since 6.1.0, and the exact core version where the automatic per-plugin header registration
 *    landed in `wp-settings.php` could not be confirmed from local source alone (no docs-memory
 *    substitute — see the standing rule to source-verify, not assume). Older core in our supported
 *    range may lack it, in which case this call is the ONLY thing that makes the bundled `.mo`
 *    discoverable at all (we are not wp.org-distributed, so no language pack ever populates
 *    `wp-content/languages/plugins/` for us).
 *  - The call is idempotent/harmless when core has already registered the same path, so keeping it
 *    costs nothing and is standard, Plugin-Check-expected practice regardless.
 *
 * Hooked to `init` (not `plugins_loaded`, where this plugin otherwise boots) per the exact hook
 * `_load_textdomain_just_in_time()` names in its `_doing_it_wrong()` guard (same file, ~line 1449):
 * "Translations should be loaded at the init action or later." None of this plugin's own `__()`
 * calls run before `init` (they're all inside admin-screen/checkout/REST callbacks that fire later),
 * so this is both safe and the version-proof choice across older WP releases too.
 */
add_action(
	'init',
	static function () {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- that "discouraged" guidance is for wp.org-hosted plugins with a translate.wordpress.org language pack; we ship via GitHub/zip, so nothing downloads our .mo into wp-content/languages/plugins/ and this call is what registers our bundled languages/ dir with the JIT loader (see the docblock above for the source-verified explanation).
		load_plugin_textdomain(
			'zippendo-for-woocommerce',
			false,
			dirname( plugin_basename( ZIPPENDO_WC_FILE ) ) . '/languages'
		);
	}
);

add_action(
	'plugins_loaded',
	static function () {
		Plugin::instance();
	}
);
