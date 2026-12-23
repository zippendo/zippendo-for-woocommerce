=== Zippendo for WooCommerce ===
Contributors: zippendo
Tags: shipping, pickup points, checkout, denmark, logistics
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 11.4
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live shipping rates and service point selection from Zippendo at WooCommerce checkout.

== Description ==

Zippendo for WooCommerce connects your WooCommerce store to the [Zippendo](https://zippendo.com)
shipping platform, bringing **live carrier shipping rates** and **service point (pickup point)
selection** to your checkout — for both the classic (shortcode) checkout and the block-based Cart &
Checkout.

* **Live shipping rates.** Add the Zippendo shipping method to any shipping zone and the cart is
  rated in real time against your shipping rules in Zippendo.
* **Service point selection.** When a shipping method delivers to a service point, your customers
  choose one near them right at checkout — no separate carrier widget, no back-and-forth after the
  order is placed. Each service point shows its carrier's logo, and with your own Google Maps key
  saved in Zippendo, a map beside the list.
* **Works with both checkouts.** The service point picker works in the classic checkout and in the
  block-based Cart & Checkout, so it fits whichever checkout your theme uses.
* **Order sync.** The chosen service point is stamped onto the order and shown on the admin order
  screen, in order emails, and on the thank-you / order-details pages.
* **Optional fallback rate.** Configure a flat fallback shipping rate to offer shoppers if Zippendo
  can't be reached, so checkout never breaks.

**Requires a free [Zippendo](https://zippendo.com) account** and a checkout token, generated in
Zippendo under Order channels → your webshop → Orders & checkout → Generate token.

= Requirements =

* WooCommerce 8.0 or newer, active.
* A Zippendo account and a checkout token from Zippendo (see Installation below).
* PHP 8.1+.

== External services ==

This plugin connects your store to two external services: the **Zippendo API**, always, and **Google
Maps**, only when you saved your own Google Maps key in Zippendo.

= Zippendo API =

This plugin connects your store to the **Zippendo API** (`api.zippendo.com`), a shipping and
logistics platform operated by Zippendo, to fetch live shipping rates and service point locations for
your checkout, and the carrier logos and the Google Maps key the service point picker shows them
with. This is a core, required feature of the plugin — it cannot calculate Zippendo shipping
rates or offer service point selection without it.

**What is sent:**

* The shopper's checkout destination address: country, postal code, city, and street address. No
  name, email address, or phone number is sent.
* The cart contents needed to calculate a shipping rate: each line's SKU, quantity, unit price,
  weight, and size (length, width, and height), plus the cart's currency, subtotal, total weight, and
  total quantity.
* When a shopper selects a service point at checkout, the chosen point's id (so the selection can be
  validated against a fresh lookup and stored on the order).

**What is never sent:** payment details (card numbers, bank details, etc.), customer account data, or
any personal data beyond the address entered at checkout. Your Zippendo checkout key authenticates
these requests but is never transmitted as data, and — like the destination address — it is never
written to the WooCommerce debug log, even with debug logging enabled.

**When it is sent:**

* Whenever WooCommerce calculates shipping rates for the cart or checkout.
* Whenever the checkout lists the service points near a shopper's address, and when a shopper
  selects one.
* When the checkout lists service points, your store also asks Zippendo for the carrier logos and
  the Google Maps key you saved in Zippendo, at most once every 10 minutes (once a minute while
  Zippendo cannot answer or has not sent every logo yet). This request sends no cart or customer data.
* When a store administrator clicks "Test connection" on the plugin's settings screen
  (WooCommerce → Settings → Shipping → Zippendo) — this is a connectivity check only and sends no
  cart or customer data.

Shoppers' browsers never contact Zippendo: your store makes these requests, and the carrier logos
reach the checkout inside your store's own answers.

By using this plugin, you agree to Zippendo's
[Terms of Service](https://zippendo.com/legal/terms-of-service) and
[Privacy Policy](https://zippendo.com/legal/privacy-policy).

= Google Maps =

When you save your own Google Maps key in Zippendo (on your webshop's **Orders & checkout** tab), the
service point picker shows the service points on a Google map beside the list. The shopper's browser
then loads the map from Google (`maps.googleapis.com` and `maps.gstatic.com`, and the map's font from
`fonts.googleapis.com` and `fonts.gstatic.com`) with your key, only when the shopper opens the
service point window. Google receives the shopper's IP address and browser details, as with any page
it serves, and which part of the map is shown. Without a key saved in Zippendo, nothing is loaded
from Google.

Google Maps is provided by Google: see the
[Google Maps Platform Terms of Service](https://cloud.google.com/maps-platform/terms) and
[Google's Privacy Policy](https://policies.google.com/privacy).

== Installation ==

1. Upload the `zippendo-for-woocommerce` folder to `/wp-content/plugins/`, or install it via
   **Plugins → Add New → Upload Plugin** in wp-admin.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Make sure **WooCommerce 8.0 or newer** is installed and active.
4. Log in to [Zippendo](https://zippendo.com), open your webshop under **Order channels** and click
   **Generate token** on the **Orders & checkout** tab. Copy the token straight away: Zippendo shows
   it only once.
5. In WordPress, go to **WooCommerce → Settings → Shipping → Zippendo** and paste the token into
   **Checkout API key**. Click **Test connection** to confirm it works.
6. Go to **WooCommerce → Settings → Shipping**, open each shipping zone you ship to, and add the
   **Zippendo** shipping method to it.

Live rates and service point selection are now available at checkout.

== Frequently Asked Questions ==

= Do I need a Zippendo account? =

Yes. Zippendo for WooCommerce is a connector to the Zippendo shipping platform — you need a Zippendo
account and a checkout token to use it. Sign up at [zippendo.com](https://zippendo.com).

= Where do I find my checkout token? =

In Zippendo, open your webshop under **Order channels** and click **Generate token** on the
**Orders & checkout** tab. Paste the token into **Checkout API key** under
**WooCommerce → Settings → Shipping → Zippendo**, then click **Test connection** to verify it.

= Does this plugin require WooCommerce? =

Yes. WooCommerce 8.0 or newer must be installed and active.

= Which carriers are supported? =

Whichever carriers and shipping rules you've set up in Zippendo — this plugin
doesn't hard-code any single carrier. If a configured rule is a service point rate,
shoppers automatically get the service point picker for it at checkout.

= Does this work with the block-based checkout? =

Yes. The service point picker is available on both the classic (`[woocommerce_checkout]`) checkout
and the WooCommerce Cart & Checkout blocks.

= Shoppers see "Service points could not be loaded" =

If shoppers see this every time, a security plugin may be blocking the service point search for
visitors who are not logged in. In that plugin's REST API settings, allow `zippendo/v1`.

= What data does this plugin send to Zippendo, and is it GDPR-compliant? =

See the **External services** section above for the exact data sent. No payment data or customer
account data is ever sent — only the checkout destination address and the cart contents needed to
calculate a shipping rate, and, when applicable, the chosen service point's id. Review Zippendo's
[Privacy Policy](https://zippendo.com/legal/privacy-policy) for how that data is processed.

= What happens if Zippendo can't be reached? =

If you've enabled the optional **fallback rate** (WooCommerce → Settings → Shipping → Zippendo),
shoppers are offered a flat shipping rate instead, so checkout never breaks. Otherwise, no Zippendo
rate is offered for that request.

== Screenshots ==

1. Classic (shortcode) checkout: the three Zippendo shipping rates, with live DKK prices, in the
   order review table.
2. Classic checkout: the PostNord Pakkeshop rate selected and the service point picker open,
   listing nearby service points with their distance and opening hours.
3. Block-based (Cart & Checkout blocks) checkout: the same rate selected, with the chosen service
   point shown under the shipping options.
4. The Zippendo settings screen (WooCommerce → Settings → Shipping → Zippendo): the checkout API
   key, the connection test and the optional fallback rate.
5. An order in WooCommerce: the chosen service point under the shipping address, and the Zippendo
   shipping method the customer chose, with its price, under the ordered items.

== Changelog ==

= 0.3.1 =
* The plugin's link on the Plugins screen opens its setup guide.

= 0.3.0 =
* A new service point picker in the classic and block-based checkouts: shoppers see the service
  points near their shipping address, with address, distance and opening hours, before they choose.
* Each service point shows its carrier's logo. With your own Google Maps key saved in Zippendo, the
  service points also show on a map beside the list.
* Zippendo for WooCommerce is now also available in German, Swedish, Norwegian, Finnish, Dutch,
  French and Polish, including the regional and formal variants of those languages that WordPress
  offers (they use the same translation).
* A chosen service point is dropped when the shipping country changes, not only the postcode.
* A checkout left open for a day keeps finding service points.
* The order screen, order emails, the order confirmation page and the order page in the customer's
  account say "Service point" where they said "Pickup point".
* Runs on PHP 8.6 without deprecation notices in your error log.

= 0.2.0 =
* Sends each product's length, width and height with the checkout rate request, so shipping rules
  with an item size condition work for your store. A side left blank is not sent, and a product
  with no size counts as fitting.

= 0.1.0 =
* Initial release: Zippendo shipping method with live rates, pickup point selection for both the
  classic and block-based checkout, order sync, and an optional fallback rate.

== Upgrade Notice ==

= 0.3.0 =
A new service point picker. Shoppers who had the block-based checkout open during the update must reload it before they can choose a service point.

== Development ==

Development happens here: [https://github.com/zippendo/zippendo-for-woocommerce](https://github.com/zippendo/zippendo-for-woocommerce)

The checkout scripts in `build/` and the service point picker in `assets/service-point-picker/` are
minified. Their TypeScript source is in `client/` and `client/service-point-picker/`, with the build
configuration they were made with (`package.json`, `webpack.config.js`, `tsconfig.json`, the picker's
`build.ts`). This configuration builds only inside the Zippendo repository, because it takes its
dependency versions from there.
