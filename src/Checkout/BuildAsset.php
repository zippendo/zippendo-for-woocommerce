<?php
/**
 * Reads the manifest `@wordpress/scripts` writes next to a built script.
 *
 * @package Zippendo\WooCommerce
 */

namespace Zippendo\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * The dependency handles and content-hash version of a built entry (`build/<entry>.asset.php`), which
 * both checkout scripts are registered with.
 */
final class BuildAsset {

	/**
	 * Read a `*.asset.php`. Falls back to no dependencies and the plugin version when the build
	 * manifest is missing.
	 *
	 * @param string $asset_path Absolute path of the manifest.
	 * @return array{dependencies: string[], version: string}
	 */
	public static function read( string $asset_path ): array {
		if ( is_readable( $asset_path ) ) {
			$asset = include $asset_path;
			if ( is_array( $asset ) && isset( $asset['dependencies'], $asset['version'] ) && is_array( $asset['dependencies'] ) ) {
				return array(
					'dependencies' => array_map( 'strval', $asset['dependencies'] ),
					'version'      => (string) $asset['version'],
				);
			}
		}

		return array(
			'dependencies' => array(),
			'version'      => defined( 'ZIPPENDO_WC_VERSION' ) ? (string) ZIPPENDO_WC_VERSION : '',
		);
	}
}
