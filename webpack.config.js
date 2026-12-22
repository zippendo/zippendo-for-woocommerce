/**
 * Webpack config for the Zippendo checkout scripts.
 *
 * Extends `@wordpress/scripts`' default config (webpack 5 + the WordPress babel preset + the
 * DependencyExtractionWebpackPlugin that emits the `*.asset.php` manifest). We change three things:
 *
 *  - entry: the two checkouts' TypeScript sources, which share `client/service-point/`: the block
 *    checkout's inner block (`client/blocks/service-point/index.tsx`) and the classic checkout's script
 *    (`client/classic/index.ts`). The service point picker itself is not bundled: both use the vendored
 *    bundle in `assets/service-point-picker/` through its global and import only its types.
 *  - output: emit into the shipped plugin's `build/` dir (gitignored, biome/knip-excluded) so the
 *    PHP `BlocksIntegration` and `ClassicCheckout` can register `build/<entry>.js` + its `*.asset.php`.
 *  - dependency extraction: the default plugin already maps every `@wordpress/*` import (and `jquery`)
 *    to its runtime global + script handle. We additionally map the `@woocommerce/*` packages we
 *    import — `@woocommerce/blocks-checkout` to `window.wc.blocksCheckout` + the `wc-blocks-checkout`
 *    handle, `@woocommerce/settings` to `window.wc.wcSettings` + `wc-settings`. That mapping is
 *    WooCommerce 10.9's source of truth (verified in `src/Blocks/DependencyDetection.php::WC_GLOBAL_EXPORTS`
 *    and `AssetsController::register_script`), and putting `wc-blocks-checkout` in our asset deps is what
 *    makes `window.wc.blocksCheckout` available to the bundle AND satisfies WC 10.9's runtime
 *    dependency-detection guard.
 */
const path = require("path")
const defaultConfig = require("@wordpress/scripts/config/webpack.config")

// The non-@wordpress runtime dependencies we import, mapped to their global + WP script handle.
const WC_EXTERNALS = {
  "@woocommerce/blocks-checkout": { global: ["wc", "blocksCheckout"], handle: "wc-blocks-checkout" },
  "@woocommerce/settings": { global: ["wc", "wcSettings"], handle: "wc-settings" }
}

// Reuse the exact DependencyExtractionWebpackPlugin class (and options) wp-scripts ships, so our
// `@woocommerce/*` mapping is added on top of its built-in `@wordpress/*` handling. Returning
// undefined from requestToExternal/requestToHandle falls back to the plugin's default behavior.
const defaultDEWP = defaultConfig.plugins.find(
  (plugin) => plugin.constructor && plugin.constructor.name === "DependencyExtractionWebpackPlugin"
)
const DependencyExtractionWebpackPlugin = defaultDEWP.constructor

module.exports = {
  ...defaultConfig,
  entry: {
    "blocks-checkout": path.resolve(__dirname, "client/blocks/service-point/index.tsx"),
    "classic-service-point": path.resolve(__dirname, "client/classic/index.ts")
  },
  output: {
    ...defaultConfig.output,
    path: path.resolve(__dirname, "zippendo-for-woocommerce/build")
  },
  plugins: [
    ...defaultConfig.plugins.filter(
      (plugin) => !(plugin.constructor && plugin.constructor.name === "DependencyExtractionWebpackPlugin")
    ),
    new DependencyExtractionWebpackPlugin({
      ...defaultDEWP.options,
      requestToExternal(request) {
        if (WC_EXTERNALS[request]) {
          return WC_EXTERNALS[request].global
        }
      },
      requestToHandle(request) {
        if (WC_EXTERNALS[request]) {
          return WC_EXTERNALS[request].handle
        }
      }
    })
  ]
}
