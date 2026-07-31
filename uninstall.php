<?php
/**
 * Uninstall routine for Zippendo for WooCommerce.
 *
 * Runs only when the plugin is deleted from the WordPress admin. Removes the options this plugin
 * owns and every `zippendo_rates_*` rates-lookup transient written by {@see \Zippendo\WooCommerce\Api\RatesCache}.
 * Later phases append their option keys to the array below so this file stays the authoritative
 * cleanup list.
 *
 * @package Zippendo\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$zippendo_wc_option_names = array(
	'zippendo_wc_settings',
	'zippendo_checkout_key',
	'zippendo_fallback_enabled',
	'zippendo_fallback_label',
	'zippendo_fallback_cost',
	'zippendo_debug',
	'zippendo_api_base',
);

/**
 * Delete every option this plugin owns, plus its `zippendo_rates_*` rates-lookup transients, on
 * whichever site `$wpdb` is currently pointed at.
 *
 * `RatesCache` (`Api\RatesCache::TRANSIENT_PREFIX`) keys each cached lookup as
 * `zippendo_rates_<md5>`, one per distinct `{destination, cart}` payload — there is no bounded,
 * enumerable list of these to pass to `delete_transient()`, and WordPress has no wildcard transient
 * API. A scoped, `$wpdb->prepare()`'d `LIKE` delete against the options table's
 * `_transient_zippendo_rates_*` / `_transient_timeout_zippendo_rates_*` rows (the two rows
 * `set_transient()`/`get_transient()` store per transient — value and expiry) is the accepted wp.org
 * uninstall pattern for exactly this case, and is deliberately narrow: the prefix is specific to this
 * plugin's own transients, so it cannot touch any other plugin's data.
 *
 * @param array<int, string> $option_names Option names to remove via {@see delete_option()}.
 * @return void
 */
function zippendo_wc_uninstall_site( array $option_names ): void {
	global $wpdb;

	foreach ( $option_names as $option_name ) {
		delete_option( $option_name );
	}

	$zippendo_wc_transient_like = $wpdb->esc_like( '_transient_zippendo_rates_' ) . '%';
	$zippendo_wc_timeout_like   = $wpdb->esc_like( '_transient_timeout_zippendo_rates_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- there is no wildcard delete_transient()/wp_cache_delete() API; this prepared, plugin-scoped LIKE delete against the options table is the accepted wp.org uninstall pattern for cleaning up an unbounded set of transient keys (see the docblock above), and caching is moot — the plugin (and any cache of its data) is being removed.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$zippendo_wc_transient_like,
			$zippendo_wc_timeout_like
		)
	);
}

if ( is_multisite() ) {
	// Network-wide uninstall: `uninstall.php` itself is not run per-site automatically, so every
	// transient (`set_transient()`/`get_transient()` are per-site, not network-wide — see RatesCache)
	// and every option this plugin may have written on ANY site needs its own `switch_to_blog()` pass.
	$zippendo_wc_site_ids = get_sites( array( 'fields' => 'ids' ) );

	foreach ( $zippendo_wc_site_ids as $zippendo_wc_site_id ) {
		switch_to_blog( (int) $zippendo_wc_site_id );
		zippendo_wc_uninstall_site( $zippendo_wc_option_names );
		restore_current_blog();
	}
} else {
	zippendo_wc_uninstall_site( $zippendo_wc_option_names );
}
