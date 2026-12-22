import type { PickerMap } from "./host"
import { isMapModule, type MapHandle, type MapModule, type MapPoint } from "./map/contract"
import { abortAfter } from "./timing"

const MAP_SCRIPT_TIMEOUT_MS = 15_000

let moduleLoad: Promise<MapModule> | null = null

/** The map script (`PickerOptions.mapScriptUrl`), loaded once per page on the first search answer that carries a map. */
const loadMapModule = (url: string): Promise<MapModule> => {
  moduleLoad ??= abortAfter(
    () =>
      new Promise<MapModule>((resolve, reject) => {
        const settle = (): void => {
          const registered = window.zippendoParcelShopMap
          if (isMapModule(registered)) resolve(registered)
          else reject(new Error("parcel-shop-picker-map.js did not register"))
        }
        if (isMapModule(window.zippendoParcelShopMap)) {
          settle()
          return
        }
        const script = document.createElement("script")
        script.src = url
        script.async = true
        script.onload = settle
        script.onerror = () => reject(new Error("parcel-shop-picker-map.js did not load"))
        document.head.append(script)
      }),
    MAP_SCRIPT_TIMEOUT_MS
  )
  return moduleLoad
}

export interface MapSlot {
  /** True once the map failed for good; the window then drops its map column. */
  readonly failed: boolean
  show(map: PickerMap, points: readonly MapPoint[], checkedCode: string | null): void
  destroy(): void
}

export interface MapSlotOptions {
  scriptUrl: string
  language: string | null
  region: string | null
  onSelect(code: string): void
  onFail(): void
}

/** One view's map: loads the module and mounts it on the first `show`, and reports a failure once. */
export const createMapSlot = (container: HTMLElement, options: MapSlotOptions): MapSlot => {
  let handle: MapHandle | null = null
  let starting = false
  let failed = false
  let latest: { points: readonly MapPoint[]; checkedCode: string | null } | null = null

  const fail = (): void => {
    if (failed) return
    failed = true
    handle?.destroy()
    handle = null
    options.onFail()
  }

  return {
    get failed() {
      return failed
    },
    show(map, points, checkedCode) {
      if (failed) return
      latest = { points, checkedCode }
      if (handle) {
        // Runs inside the picker's re-render: a throwing map must cost the map, never the list or the save.
        try {
          handle.update(points, checkedCode)
        } catch {
          fail()
        }
        return
      }
      if (starting) return
      starting = true
      loadMapModule(options.scriptUrl).then((mapModule) => {
        if (failed) return
        try {
          handle = mapModule.mount(container, {
            apiKey: map.googleMapsApiKey,
            language: options.language,
            region: options.region,
            onSelect: options.onSelect,
            onError: fail
          })
          if (latest) handle.update(latest.points, latest.checkedCode)
        } catch {
          fail()
        }
      }, fail)
    },
    destroy() {
      failed = true
      handle?.destroy()
      handle = null
    }
  }
}
