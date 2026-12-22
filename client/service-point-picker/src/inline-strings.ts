import type { StringKey } from "./strings"

// Not in strings.ts, which Shopify's cart bundle imports: the minifier names symbols from each bundled file's text,
// dead code included, so these tables there would rewrite the Shopify asset for texts the cart never shows.

/**
 * Every text the inline (checkout) mount shows: what a WooCommerce or Magento host supplies in the buyer's language.
 * `inline.test.ts` fails when the mount asks for a key outside this list.
 */
export const INLINE_STRING_KEYS = [
  "choose_point",
  "title",
  "close",
  "selected",
  "change",
  "search",
  "searching",
  "address_postcode_required",
  "search_error",
  "results_one",
  "results_few",
  "results_many",
  "results_other",
  "no_results",
  "opening_hours",
  "closed",
  "choose",
  "saving",
  "save_error",
  "unavailable",
  "choose_again",
  "saved",
  "cancel"
] as const satisfies readonly StringKey[]

/**
 * English for every key: what a host's missing text falls back to in the browser bundle (`global-input.ts`). The
 * Shopify theme's `en.default.json` must say the same; its `config.test.ts` pins that.
 */
export const ENGLISH_STRINGS: Readonly<Record<StringKey, string>> = {
  delivery_title: "Choose a shipping method",
  home: "Home delivery",
  pickup: "Service point",
  home_hint: "Choose home delivery at checkout.",
  title: "Pickup at a service point",
  intro: "Find a service point near you, then choose the matching shipping method at checkout.",
  country: "Country",
  postcode: "Postcode",
  search: "Find service points",
  searching: "Searching…",
  postcode_required: "Enter a postcode.",
  results_one: "{count} service point found.",
  results_few: "{count} service points found.",
  results_many: "{count} service points found.",
  results_other: "{count} service points found.",
  no_results: "No service points found near {postcode}.",
  search_error: "Service points could not be loaded. Try again.",
  opening_hours: "Opening hours",
  closed: "Closed",
  choose: "Use this service point",
  saving: "Saving…",
  save_error: "Your service point could not be saved. Try again.",
  selected: "Service point:",
  saved: "Service point saved.",
  removed: "Service point removed.",
  change: "Change",
  remove: "Remove",
  cancel: "Cancel",
  checkout_hint_rate: "At checkout, choose the shipping method “{rate}”.",
  checkout_hint: "At checkout, choose the shipping method for your service point.",
  close: "Close",
  choose_point: "Choose a service point",
  unavailable: "This service point is no longer available. Choose another one.",
  choose_again: "Your shipping method or address changed. Choose a service point again.",
  address_postcode_required: "Enter your postcode in the shipping address to see service points."
}
