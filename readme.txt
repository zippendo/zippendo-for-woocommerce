=== Zippendo for WooCommerce ===
Contributors: zippendo
Tags: shipping, pickup points, checkout, denmark, logistics
Requires at least: 6.5
Tested up to: 7.0
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 10.9
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live shipping rates and pickup point selection from Zippendo at WooCommerce checkout.

== Description ==

Zippendo for WooCommerce connects your WooCommerce store to the [Zippendo](https://zippendo.com)
shipping platform, bringing **live carrier shipping rates** and **pickup point (service point)
selection** to your checkout — for both the classic (shortcode) checkout and the block-based Cart &
Checkout.

* **Live shipping rates.** Add the Zippendo shipping method to any shipping zone and the cart is
  rated in real time against the carriers and shipping rules configured in your Zippendo dashboard.
* **Pickup point selection.** When a shipping rate is a pickup-point (service point) rate, shoppers
  choose their preferred nearby location right at checkout — no separate carrier widget, no
  back-and-forth after the order is placed.
* **Works with both checkouts.** The pickup-point selector ships as both a classic-checkout script
  and a native WooCommerce Blocks inner block, so it works whichever checkout your theme uses.
* **Order sync.** The chosen pickup point is stamped onto the order and shown on the admin order
  screen, in order emails, and on the thank-you / order-details pages.
* **Optional fallback rate.** Configure a flat fallback shipping rate to offer shoppers if Zippendo
  can't be reached, so checkout never breaks.

**Requires a free [Zippendo](https://zippendo.com) account** and a checkout key, generated from your
Zippendo dashboard under Order Channels → WooCommerce.

= Requirements =

* WooCommerce 8.0 or newer, active.
* A Zippendo account and a checkout key (see Installation below).
* PHP 8.1+.

== External services ==

This plugin connects your store to the **Zippendo API** (`api.zippendo.com`), a shipping and
logistics platform operated by Zippendo, to fetch live shipping rates and pickup point locations for
your checkout. This is a core, required feature of the plugin — it cannot calculate Zippendo shipping
rates or offer pickup point selection without it.

**What is sent:**

* The shopper's checkout destination address: country, postal code, city, and street address. No
  name, email address, or phone number is sent.
* The cart contents needed to calculate a shipping rate: each line's SKU, quantity, unit price,
  weight, and size (length, width, and height), plus the cart's currency, subtotal, total weight, and
  total quantity.
* When a shopper selects a pickup point at checkout, the chosen point's id (so the selection can be
  validated against a fresh lookup and stored on the order).

**What is never sent:** payment details (card numbers, bank details, etc.), customer account data, or
any personal data beyond the address entered at checkout. Your Zippendo checkout key authenticates
these requests but is never transmitted as data, and — like the destination address — it is never
written to the WooCommerce debug log, even with debug logging enabled.

**When it is sent:**

* Whenever WooCommerce calculates shipping rates for the cart or checkout.
* Whenever a shopper searches for, or selects, a nearby pickup point during checkout.
* When a store administrator clicks "Test connection" on the plugin's settings screen
  (WooCommerce → Settings → Shipping → Zippendo) — this is a connectivity check only and sends no
  cart or customer data.

By using this plugin, you agree to Zippendo's
[Terms of Service](https://zippendo.com/legal/terms-of-service) and
[Privacy Policy](https://zippendo.com/legal/privacy-policy).

== Installation ==

1. Upload the `zippendo-for-woocommerce` folder to `/wp-content/plugins/`, or install it via
   **Plugins → Add New → Upload Plugin** in wp-admin.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Make sure **WooCommerce 8.0 or newer** is installed and active.
4. Log in to your [Zippendo dashboard](https://zippendo.com) and generate a checkout key under
   **Order Channels → WooCommerce**.
5. In WordPress, go to **WooCommerce → Settings → Shipping → Zippendo** and paste the checkout key.
   Click **Test connection** to confirm it works.
6. Go to **WooCommerce → Settings → Shipping**, open each shipping zone you ship to, and add the
   **Zippendo** shipping method to it.

Live rates and pickup point selection are now available at checkout.

== Frequently Asked Questions ==

= Do I need a Zippendo account? =

Yes. Zippendo for WooCommerce is a connector to the Zippendo shipping platform — you need a Zippendo
account and a checkout key to use it. Sign up at [zippendo.com](https://zippendo.com).

= Where do I find my checkout key? =

In your Zippendo dashboard, under **Order Channels → WooCommerce**. Paste it into
**WooCommerce → Settings → Shipping → Zippendo**, then click **Test connection** to verify it.

= Does this plugin require WooCommerce? =

Yes. WooCommerce 8.0 or newer must be installed and active.

= Which carriers are supported? =

Whichever carriers and shipping rules you've configured in your Zippendo dashboard — this plugin
doesn't hard-code any single carrier. If a configured rule is a pickup-point (service point) rate,
shoppers automatically get the pickup-point selector for it at checkout.

= Does this work with the block-based checkout? =

Yes. The pickup-point selector is available on both the classic (`[woocommerce_checkout]`) checkout
and the WooCommerce Cart & Checkout blocks.

= What data does this plugin send to Zippendo, and is it GDPR-compliant? =

See the **External services** section above for the exact data sent. No payment data or customer
account data is ever sent — only the checkout destination address and the cart contents needed to
calculate a shipping rate, and, when applicable, the chosen pickup point's id. Review Zippendo's
[Privacy Policy](https://zippendo.com/legal/privacy-policy) for how that data is processed.

= What happens if Zippendo can't be reached? =

If you've enabled the optional **fallback rate** (WooCommerce → Settings → Shipping → Zippendo),
shoppers are offered a flat shipping rate instead, so checkout never breaks. Otherwise, no Zippendo
rate is offered for that request.

== Screenshots ==

1. Classic (shortcode) checkout: the three Zippendo shipping rates, with live DKK prices, in the
   order review table.
2. Classic checkout: the PostNord Pakkeshop pickup-point rate selected, showing the pickup-point
   dropdown populated with nearby locations and the chosen point confirmed.
3. Block-based (Cart & Checkout blocks) checkout: the same pickup-point rate selected, with the
   forced inner-block pickup-point selector populated and a point chosen.
4. The Zippendo settings screen (WooCommerce → Settings → Shipping → Zippendo): checkout key,
   connection test, and the optional fallback rate.
5. The chosen pickup point shown on the admin order screen, alongside the order's Zippendo rate
   and service-point line-item meta.

== Changelog ==

= 0.2.0 =
* Sends each product's length, width and height with the checkout rate request, so shipping rules
  with an item size condition work for your store. A side left blank is not sent, and a product
  with no size counts as fitting.

= 0.1.0 =
* Initial release: Zippendo shipping method with live rates, pickup point selection for both the
  classic and block-based checkout, order sync, and an optional fallback rate.

== Development ==

Development happens here: [https://github.com/zippendo/zippendo-for-woocommerce](https://github.com/zippendo/zippendo-for-woocommerce)
