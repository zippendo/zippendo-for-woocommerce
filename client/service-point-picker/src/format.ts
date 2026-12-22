import type { PickerPoint, PickerRate } from "./host"
import { formatWeeklyHours, type WeeklyHours } from "./hours-format"
import { formatDistance as formatPointDistance } from "./point-text"
import type { CardKey } from "./strings"

/** Offered when the host lists no countries (on Shopify, a snippet that lists none). */
export const FALLBACK_COUNTRIES = ["DK", "SE", "NO", "FI", "DE", "NL", "PL", "FR"] as const

const FALLBACK_LOCALE = "en"

/** `Intl` throws a RangeError for a malformed locale tag; such a tag falls back to English formatting. */
const withLocale = <T>(locale: string | null, create: (locale: string) => T): T => {
  try {
    return create(locale ?? FALLBACK_LOCALE)
  } catch {
    return create(FALLBACK_LOCALE)
  }
}

/** The checkout picker's "400 m" / "1,2 km", so a buyer reads one format in the cart and at checkout. */
export const formatDistance = (meters: number, locale: string | null): string =>
  withLocale(locale, (tag) => formatPointDistance(meters, tag))

/** Replaces `{name}` placeholders; an unknown placeholder is left as written. */
export const interpolate = (template: string, values: Readonly<Record<string, string | number>>): string =>
  template.replace(/\{(\w+)\}/g, (placeholder, name: string) => {
    const value = values[name]
    return value === undefined ? placeholder : String(value)
  })

const RESULT_KEYS: Readonly<Record<string, CardKey>> = {
  one: "results_one",
  few: "results_few",
  many: "results_many"
}

/** The "{count} parcel shops found" form for `count` in the buyer's language (Polish has four). */
export const resultsKey = (count: number, locale: string | null): CardKey => {
  const category = withLocale(locale, (tag) => new Intl.PluralRules(tag)).select(count)
  return RESULT_KEYS[category] ?? "results_other"
}

/** The storefront's country first, then the store's other selling countries by name in the buyer's language. */
export const countryOptions = (
  storefrontCountry: string | null,
  storeCountries: readonly string[],
  locale: string | null
): string[] => {
  const pool = storeCountries.length > 0 ? storeCountries : FALLBACK_COUNTRIES
  const collator = withLocale(locale, (tag) => new Intl.Collator(tag))
  const others = pool
    .filter((country) => country !== storefrontCountry)
    .map((country) => ({ country, name: countryName(country, locale) }))
    .sort((a, b) => collator.compare(a.name, b.name))
    .map(({ country }) => country)
  return storefrontCountry ? [storefrontCountry, ...others] : others
}

/** "Danmark" for `DK` in Danish, or the code itself where `Intl.DisplayNames` is missing (Safari before 14.1). */
export const countryName = (country: string, locale: string | null): string => {
  if (typeof Intl.DisplayNames !== "function") return country
  return withLocale(locale, (tag) => new Intl.DisplayNames([tag], { type: "region" })).of(country) ?? country
}

/** A group's heading: the rate name, with the carrier added when the name does not already say it. */
export const rateHeading = (rate: Pick<PickerRate, "label" | "carrierName">): string => {
  const carrier = (rate.carrierName ?? "").trim()
  return !carrier || rate.label.toLowerCase().includes(carrier.toLowerCase())
    ? rate.label
    : `${rate.label} · ${carrier}`
}

/** The rate groups worth showing (empty ones dropped) and how many shops they hold. */
export const visibleResults = (rates: readonly PickerRate[]): { groups: PickerRate[]; count: number } => {
  const groups = rates.filter((rate) => rate.points.length > 0)
  return { groups, count: groups.reduce((total, rate) => total + rate.points.length, 0) }
}

/** Grouped opening hours as "Mon–Fri" / "08:00–20:00" rows in the buyer's language; an empty `times` means closed. */
export const formatHours = (hours: WeeklyHours, locale: string | null): Array<{ days: string; times: string }> =>
  withLocale(locale, (tag) => formatWeeklyHours(hours, tag))

/** The carrier's own opening-hours lines, which the list shows when a point has no grouped hours. */
export const openingLines = (point: Pick<PickerPoint, "openingHours">): readonly string[] => point.openingHours ?? []
