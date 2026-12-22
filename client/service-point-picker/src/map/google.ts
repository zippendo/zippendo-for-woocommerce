import { abortAfter } from "../timing"

/**
 * The part of the Google Maps JavaScript API the cart map uses, typed by hand so the storefront build needs no
 * `@types/google.maps`. Legacy `Marker`, not `AdvancedMarkerElement`: the latter needs a Map ID, which every
 * merchant would have to create.
 */
export interface LatLngLiteral {
  lat: number
  lng: number
}

export interface GoogleSize {
  readonly width: number
  readonly height: number
}

export interface GooglePoint {
  readonly x: number
  readonly y: number
}

export interface GoogleLatLngBounds {
  extend(point: LatLngLiteral): GoogleLatLngBounds
  contains(point: LatLngLiteral): boolean
}

export interface GoogleMap {
  fitBounds(bounds: GoogleLatLngBounds, padding?: number): void
  setCenter(point: LatLngLiteral): void
  setZoom(zoom: number): void
  getZoom(): number | undefined
  getBounds(): GoogleLatLngBounds | null | undefined
  panTo(point: LatLngLiteral): void
}

export interface GoogleMarkerIcon {
  url: string
  scaledSize: GoogleSize
  anchor: GooglePoint
}

export interface GoogleMarker {
  setMap(map: GoogleMap | null): void
  setIcon(icon: GoogleMarkerIcon | null): void
  setZIndex(zIndex: number): void
  setOpacity(opacity: number): void
  addListener(event: "click", handler: () => void): unknown
}

export interface GoogleMapOptions {
  disableDefaultUI: boolean
  zoomControl: boolean
  clickableIcons: boolean
  gestureHandling: "greedy" | "cooperative" | "auto"
}

export interface GoogleMarkerOptions {
  map: GoogleMap
  position: LatLngLiteral
  title: string
}

export interface GoogleMaps {
  Map: new (element: HTMLElement, options: GoogleMapOptions) => GoogleMap
  Marker: new (options: GoogleMarkerOptions) => GoogleMarker
  LatLngBounds: new () => GoogleLatLngBounds
  Size: new (width: number, height: number) => GoogleSize
  Point: new (x: number, y: number) => GooglePoint
  event: {
    addListenerOnce(instance: object, event: string, handler: () => void): unknown
    clearInstanceListeners(instance: object): void
  }
}

declare global {
  interface Window {
    google?: { maps?: GoogleMaps }
    /** Google calls this global when it refuses the key (wrong referrer, API not enabled, billing off). */
    gm_authFailure?: () => void
    zippendoParcelShopMapReady?: () => void
  }
}

const CALLBACK = "zippendoParcelShopMapReady"
const LOAD_TIMEOUT_MS = 15_000

export const googleMapsUrl = (apiKey: string, language: string | null, region: string | null): string => {
  const params = new URLSearchParams({ key: apiKey, v: "weekly", loading: "async", callback: CALLBACK })
  if (language) params.set("language", language)
  if (region) params.set("region", region)
  return `https://maps.googleapis.com/maps/api/js?${params.toString()}`
}

const loadedMaps = (): GoogleMaps | null => {
  const maps = window.google?.maps
  return maps && typeof maps.Map === "function" && typeof maps.Marker === "function" ? maps : null
}

let loading: Promise<GoogleMaps> | null = null

/**
 * The Maps JavaScript API, loaded once per page (a theme that already loaded it is reused: a second copy
 * breaks both). A failure stays failed for the page view, because a late copy of the script could still run.
 */
export const loadGoogleMaps = (apiKey: string, language: string | null, region: string | null): Promise<GoogleMaps> => {
  const present = loadedMaps()
  if (present) return Promise.resolve(present)
  loading ??= abortAfter(
    () =>
      new Promise<GoogleMaps>((resolve, reject) => {
        window.zippendoParcelShopMapReady = () => {
          const maps = loadedMaps()
          if (maps) resolve(maps)
          else reject(new Error("Google Maps loaded without Map and Marker"))
        }
        const script = document.createElement("script")
        script.src = googleMapsUrl(apiKey, language, region)
        script.async = true
        script.onerror = () => reject(new Error("Google Maps did not load"))
        document.head.append(script)
      }),
    LOAD_TIMEOUT_MS
  )
  return loading
}

const authFailureListeners = new Set<() => void>()
let authHooked = false
let authFailed = false

/** Calls `listener` when Google refuses the key, at once when it already has; returns the unsubscribe. */
export const onAuthFailure = (listener: () => void): (() => void) => {
  if (authFailed) {
    listener()
    return () => undefined
  }
  if (!authHooked) {
    authHooked = true
    const previous = window.gm_authFailure
    window.gm_authFailure = () => {
      authFailed = true
      previous?.()
      for (const notify of Array.from(authFailureListeners)) notify()
    }
  }
  authFailureListeners.add(listener)
  return () => {
    authFailureListeners.delete(listener)
  }
}
