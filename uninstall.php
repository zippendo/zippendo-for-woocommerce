<?php
/**
 * Uninstall routine for Zippendo for WooCommerce.
 *
 * Runs only when the plugin is deleted from the WordPress admin. Removes the options this plugin
 * owns and every transient it writes: the `zippendo_rates_*` rates lookups of
 * {@see \Zippendo\WooCommerce\Api\RatesCache} and the `zippendo_picker_*` map keys and carrier pins of
 * {@see \Zippendo\WooCommerce\Api\PickerConfig}. A new option or transient prefix goes into the arrays below,
 * so this file stays the authoritative cleanup list.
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

$zippendo_wc_transient_prefixes = array(
	'zippendo_rates_',
	'zippendo_picker_',
);

/**
 * Delete every option this plugin owns, plus its transients, on whichever site `$wpdb` is currently
 * pointed at.
 *
 * Each transient name is a prefix and a hash (`RatesCache` one per distinct `{destination, cart}`
 * payload, `PickerConfig` one per checkout key), so there is no bounded, enumerable list of names to
 * pass to `delete_transient()`, and WordPress has no wildcard transient API. A scoped,
 * `$wpdb->prepare()`'d `LIKE` delete against the options table's `_transient_<prefix>*` /
 * `_transient_timeout_<prefix>*` rows (the two rows `set_transient()` stores per transient, value and
 * expiry) is the accepted wp.org uninstall pattern for exactly this case, and is deliberately narrow:
 * each prefix is specific to this plugin, so it cannot touch any other plugin's data.
 *
 * @param array<int, string> $option_names       Option names to remove via {@see delete_option()}.
 * @param array<int, string> $transient_prefixes Transient name prefixes whose rows to remove.
 * @return void
 */
function zippendo_wc_uninstall_site( array $option_names, array $transient_prefixes ): void {
	global $wpdb;

	foreach ( $option_names as $option_name ) {
		delete_option( $option_name );
	}

	foreach ( $transient_prefixes as $transient_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- there is no wildcard delete_transient()/wp_cache_delete() API; this prepared, plugin-scoped LIKE delete against the options table is the accepted wp.org uninstall pattern for cleaning up an unbounded set of transient keys (see the docblock above), and caching is moot — the plugin (and any cache of its data) is being removed.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . $transient_prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $transient_prefix ) . '%'
			)
		);
	}
}

if ( is_multisite() ) {
	// Network-wide uninstall: `uninstall.php` itself is not run per-site automatically, so every
	// transient (`set_transient()`/`get_transient()` are per-site, not network-wide — see RatesCache)
	// and every option this plugin may have written on ANY site needs its own `switch_to_blog()` pass.
	$zippendo_wc_site_ids = get_sites( array( 'fields' => 'ids' ) );

	foreach ( $zippendo_wc_site_ids as $zippendo_wc_site_id ) {
		switch_to_blog( (int) $zippendo_wc_site_id );
		zippendo_wc_uninstall_site( $zippendo_wc_option_names, $zippendo_wc_transient_prefixes );
		restore_current_blog();
	}
} else {
	zippendo_wc_uninstall_site( $zippendo_wc_option_names, $zippendo_wc_transient_prefixes );
}
