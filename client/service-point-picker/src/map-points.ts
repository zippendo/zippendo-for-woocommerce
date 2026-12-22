import { visibleResults } from "./format"
import type { PickerMap, PickerRate } from "./host"
import type { MapPoint } from "./map/contract"
import type { SearchResults } from "./state"

/**
 * The rate's carrier pin: the answer's map pin for its carrier, else the rate's own, else null for Google's default
 * (and the list's line pin).
 */
export const pinUrl = (rate: Pick<PickerRate, "carrierSlug" | "pin">, map: PickerMap | null): string | null =>
  (map && rate.carrierSlug ? map.pins[rate.carrierSlug] : undefined) ?? rate.pin ?? null

/** One pin per listed point with coordinates, in list order, with its carrier's pin when the answer has one. */
export const mapPointsFrom = (results: SearchResults): MapPoint[] => {
  const seen = new Set<string>()
  const points: MapPoint[] = []
  for (const rate of visibleResults(results.rates).groups) {
    for (const point of rate.points) {
      const { lat, lng } = point
      if (typeof lat !== "number" || typeof lng !== "number" || seen.has(point.id)) continue
      seen.add(point.id)
      points.push({ code: point.id, lat, lng, title: point.name, icon: pinUrl(rate, results.map) })
    }
  }
  return points
}

/**
 * Whether the window shows its map column. Only an answer that carries a map (the store saved a Maps key) opens it:
 * before the first search Zippendo cannot tell, and an empty column would promise a map some stores never show.
 */
export type MapColumn = "map" | "none"

export const mapColumn = (
  results: SearchResults | null,
  options: { modal: boolean; available: boolean; failed: boolean }
): MapColumn => {
  if (!options.modal || !options.available || options.failed) return "none"
  return results?.map && mapPointsFrom(results).length > 0 ? "map" : "none"
}
