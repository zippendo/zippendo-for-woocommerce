/**
 * The picker's texts, which the host supplies in the buyer's language. Placeholders use single braces (`{count}`) so
 * Liquid's `t` filter leaves them for the script. On Shopify they are the keys under `parcel_shop_picker` in the
 * theme extension's locales, rendered through `| t` by `snippets/parcel-shop-picker-config.liquid`; the theme's
 * `config.test.ts` keeps the three lists equal.
 */
export const STRING_KEYS = [
  "delivery_title",
  "home",
  "pickup",
  "home_hint",
  "title",
  "intro",
  "country",
  "postcode",
  "search",
  "searching",
  "postcode_required",
  "results_one",
  "results_few",
  "results_many",
  "results_other",
  "no_results",
  "search_error",
  "opening_hours",
  "closed",
  "choose",
  "saving",
  "save_error",
  "selected",
  "saved",
  "removed",
  "change",
  "remove",
  "cancel",
  "checkout_hint_rate",
  "checkout_hint",
  "close"
] as const

/** The cards mount's texts: what Shopify's snippet passes. */
export type CardKey = (typeof STRING_KEYS)[number]

/** Texts only the inline mount shows; Shopify's snippet does not pass them. */
type InlineOnlyKey = "choose_point" | "unavailable" | "choose_again" | "address_postcode_required"

export type StringKey = CardKey | InlineOnlyKey
export type Translate = (key: StringKey) => string
/** Narrower than `Translate`, so a cards change that asks for an inline-only text fails to compile, not in live carts. */
export type CardTranslate = (key: CardKey) => string
