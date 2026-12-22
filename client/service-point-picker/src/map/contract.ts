import { isRecord } from "../guards"

/**
 * The contract between the picker script and its map script (on Shopify `parcel-shop-picker.js` and
 * `parcel-shop-picker-map.js`), which the main script loads on demand and which registers itself as
 * `window.zippendoParcelShopMap`. Types only, plus the guard the main script reads that global with, so neither bundle
 * pulls in the other's code.
 */

/** One pin: a listed point that has coordinates. */
export interface MapPoint {
  code: string
  lat: number
  lng: number
  title: string
  /** The carrier's pin image; null draws Google's default marker. */
  icon: string | null
}

export interface MapOptions {
  /** The merchant's own Google Maps browser key. */
  apiKey: string
  /** The storefront's language and country, so Google's labels match the shop. */
  language: string | null
  region: string | null
  onSelect(code: string): void
  /** The map cannot be shown (script blocked, key refused, no answer); called at most once per mount. */
  onError(): void
}

export interface MapHandle {
  /** Draws `points` (fitting the view when they change) and highlights `checkedCode`'s pin. */
  update(points: readonly MapPoint[], checkedCode: string | null): void
  destroy(): void
}

export interface MapModule {
  /** Returns at once; the map appears once Google Maps has loaded, and updates before that are kept. */
  mount(container: HTMLElement, options: MapOptions): MapHandle
}

declare global {
  interface Window {
    zippendoParcelShopMap?: unknown
  }
}

export const isMapModule = (value: unknown): value is MapModule => isRecord(value) && typeof value.mount === "function"
