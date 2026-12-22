/**
 * What a plain-JavaScript host's promises resolve to (the browser bundle's WooCommerce and Magento checkouts), read
 * into the `PickerHost` types before the picker sees it. A point it cannot read is dropped and the rest of the answer
 * kept; a selection or a rate it cannot read is no choice or a search error, which the buyer can retry. A field of
 * the wrong type, PHP's `null` included, reads as absent.
 */
import { isFiniteNumber, isNonEmptyString, isRecord, isString } from "./guards"
import type { PickerMap, PickerPoint, PickerRate, PickerSelection, SearchOutcome } from "./host"
import { parseWeeklyHours, type WeeklyHours } from "./hours-format"

/** An empty list is none: grouped hours, even empty, replace the carrier's own lines with an empty table. */
const parseHours = (value: unknown): WeeklyHours | null => {
  const hours = parseWeeklyHours(value)
  return hours && hours.length > 0 ? hours : null
}

const parsePoint = (value: unknown): PickerPoint | null => {
  if (!isRecord(value) || !isNonEmptyString(value.id) || !isString(value.name)) return null
  const point: PickerPoint = { id: value.id, name: value.name }
  for (const key of ["address1", "postalCode", "city", "label"] as const) {
    const text = value[key]
    if (isString(text)) point[key] = text
  }
  for (const key of ["lat", "lng", "distance"] as const) {
    const number = value[key]
    if (isFiniteNumber(number)) point[key] = number
  }
  if (value.hours !== undefined) point.hours = parseHours(value.hours)
  if (Array.isArray(value.openingHours)) point.openingHours = value.openingHours.filter(isString)
  return point
}

const parseRate = (value: unknown): PickerRate | null => {
  if (!isRecord(value) || !isNonEmptyString(value.rateId) || !Array.isArray(value.points)) return null
  const points = value.points.map(parsePoint).filter((point): point is PickerPoint => point !== null)
  const rate: PickerRate = { rateId: value.rateId, label: isString(value.label) ? value.label : "", points }
  if (isString(value.carrierName)) rate.carrierName = value.carrierName
  if (isString(value.carrierSlug)) rate.carrierSlug = value.carrierSlug
  if (isNonEmptyString(value.pin)) rate.pin = value.pin
  return rate
}

/** No key, no map. Pins come as an object; PHP sends an empty one as a list. */
const parseMap = (value: unknown): PickerMap | null => {
  if (!isRecord(value) || !isNonEmptyString(value.googleMapsApiKey)) return null
  const pins: Record<string, string> = {}
  if (isRecord(value.pins)) {
    for (const [slug, url] of Object.entries(value.pins)) if (isString(url)) pins[slug] = url
  }
  return { googleMapsApiKey: value.googleMapsApiKey, pins }
}

export const parseSelection = (value: unknown): PickerSelection | null => {
  if (!isRecord(value) || !isNonEmptyString(value.rateId)) return null
  const point = parsePoint(value.point)
  return point ? { rateId: value.rateId, point } : null
}

export const parseSearchOutcome = (value: unknown): SearchOutcome => {
  if (!isRecord(value)) return { kind: "error" }
  const { kind } = value
  if (kind === "none" || kind === "error" || kind === "off") return { kind }
  if (kind !== "found" || !Array.isArray(value.rates)) return { kind: "error" }
  const rates: PickerRate[] = []
  for (const entry of value.rates) {
    const rate = parseRate(entry)
    if (!rate) return { kind: "error" }
    rates.push(rate)
  }
  return { kind: "found", rates, map: parseMap(value.map) }
}
