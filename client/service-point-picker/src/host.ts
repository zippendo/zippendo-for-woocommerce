import type { WeeklyHours } from "./hours-format"
import type { CardTranslate, Translate } from "./strings"
import type { PickerStyle } from "./style"

/** A service point as the picker lists it; parts the host does not know are left out. */
export interface PickerPoint {
  /** Unique within one search answer: the list's radio value and what a map pin selects. */
  id: string
  name: string
  address1?: string
  postalCode?: string
  city?: string
  lat?: number
  lng?: number
  /** Metres from the searched postcode. */
  distance?: number
  /** Grouped opening hours; without them the picker lists `openingHours`. */
  hours?: WeeklyHours | null
  /** The carrier's own opening-hours lines, listed as they are when `hours` is missing. */
  openingHours?: readonly string[]
  /** The text the host stores to name the choice without its point (the Shopify cart's label attribute). */
  label?: string
}

/** One rate and its points, listed as a group under the rate's name. */
export interface PickerRate {
  rateId: string
  /** The rate's name as checkout shows it; the hint after a choice names it too. */
  label: string
  points: PickerPoint[]
  /** Added to the group's heading when `label` does not already say it. */
  carrierName?: string
  /** The key of the rate's pin in `PickerMap.pins`. */
  carrierSlug?: string
  /** The carrier's pin image (a URL or a data URI), for a host whose answer has no `PickerMap.pins` entry for it. */
  pin?: string
}

/** What the search window needs for its map: the merchant's own Google Maps browser key and a pin per carrier slug. */
export interface PickerMap {
  googleMapsApiKey: string
  pins: Record<string, string>
}

/**
 * A search answer. `none`, like `found` without points, shows "nothing found"; `error` is retryable; `off` means the
 * shop has not switched service points on, and hides the picker.
 */
export type SearchOutcome =
  | { kind: "found"; rates: PickerRate[]; map: PickerMap | null }
  | { kind: "none" }
  | { kind: "error" }
  | { kind: "off" }

export interface PickerSelection {
  rateId: string
  point: PickerPoint
}

/**
 * The platform side of the picker: where the buyer's choice is stored and how points are found. The picker itself
 * keeps nothing between page views and calls nothing but these.
 */
export interface PickerHost {
  /** The stored choice; a rejection shows the cards without one. */
  loadSelection(): Promise<PickerSelection | null>
  /**
   * Stores the choice, or clears it for null; a rejection keeps the old one and shows the retryable save error. The
   * inline mount reads a rejection with `{ reason: "unavailable" }` as the store no longer offering the point: it says
   * so and lists the points again (`isUnavailableRefusal`).
   */
  saveSelection(selection: PickerSelection | null): Promise<void>
  /** A rejection reads as `error`. */
  search(query: { countryCode: string; postalCode: string }): Promise<SearchOutcome>
}

export interface PickerOptions {
  host: PickerHost
  translate: Translate
  /** The buyer's language (`da`, `pt-BR`); null formats in English and leaves the map's language to Google. */
  locale: string | null
  /** The buyer's country: first in the country list, and the map's region. */
  country?: string | null
  /** The countries the shop sells to; none offers `FALLBACK_COUNTRIES`. */
  countries: readonly string[]
  style: PickerStyle
  /** The built map script, loaded only once a search answer carries a map; null never shows one. */
  mapScriptUrl: string | null
  /** The shop's own button whose colours the accent takes while `style.accent` is null (Shopify: the checkout button). */
  accentButtonSelector?: string
  /** The longest postcode the host's search accepts, as the postcode field's `maxlength`. */
  postcodeMaxLength?: number
}

/** The inline mount's options: its window has no country list or postcode field. */
export type InlinePickerOptions = Omit<PickerOptions, "countries" | "postcodeMaxLength">

/** The cards mount's options: it asks only for the texts Shopify's snippet passes. */
export interface CardPickerOptions extends Omit<PickerOptions, "translate"> {
  translate: CardTranslate
}
