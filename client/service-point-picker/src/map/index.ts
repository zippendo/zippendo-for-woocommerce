import type { MapHandle, MapModule, MapOptions, MapPoint } from "./contract"
import {
  type GoogleMap,
  type GoogleMapOptions,
  type GoogleMarker,
  type GoogleMaps,
  type LatLngLiteral,
  loadGoogleMaps,
  onAuthFailure
} from "./google"
import { type PinIcon, pinLooks, pointsKey } from "./markers"

const MAP_OPTIONS: GoogleMapOptions = {
  disableDefaultUI: true,
  zoomControl: true,
  clickableIcons: false,
  gestureHandling: "greedy"
}
const FIT_PADDING_PX = 48
const SINGLE_POINT_ZOOM = 15
/** fitBounds around points a few metres apart would zoom to street level, where the pins cover each other. */
const MAX_FIT_ZOOM = 16

interface Drawn {
  maps: GoogleMaps
  map: GoogleMap
  markers: Map<string, GoogleMarker>
  key: string
  checkedCode: string | null
}

const position = (point: MapPoint): LatLngLiteral => ({ lat: point.lat, lng: point.lng })

const removeMarkers = (drawn: Drawn): void => {
  for (const marker of Array.from(drawn.markers.values())) {
    drawn.maps.event.clearInstanceListeners(marker)
    marker.setMap(null)
  }
  drawn.markers.clear()
}

const fit = ({ maps, map }: Drawn, points: readonly MapPoint[]): void => {
  const [first] = points
  if (!first) return
  if (points.length === 1) {
    map.setCenter(position(first))
    map.setZoom(SINGLE_POINT_ZOOM)
    return
  }
  const bounds = new maps.LatLngBounds()
  for (const point of points) bounds.extend(position(point))
  map.fitBounds(bounds, FIT_PADDING_PX)
  maps.event.addListenerOnce(map, "idle", () => {
    if ((map.getZoom() ?? 0) > MAX_FIT_ZOOM) map.setZoom(MAX_FIT_ZOOM)
  })
}

const markerIcon = ({ maps }: Drawn, icon: PinIcon) => ({
  url: icon.url,
  scaledSize: new maps.Size(icon.width, icon.height),
  anchor: new maps.Point(icon.anchorX, icon.anchorY)
})

const draw = (
  drawn: Drawn,
  points: readonly MapPoint[],
  checkedCode: string | null,
  onSelect: (code: string) => void
): void => {
  const key = pointsKey(points)
  if (key !== drawn.key) {
    removeMarkers(drawn)
    for (const point of points) {
      const marker = new drawn.maps.Marker({ map: drawn.map, position: position(point), title: point.title })
      marker.addListener("click", () => onSelect(point.code))
      drawn.markers.set(point.code, marker)
    }
    drawn.key = key
    fit(drawn, points)
  }
  const looks = pinLooks(points, checkedCode)
  points.forEach((point, index) => {
    const marker = drawn.markers.get(point.code)
    const look = looks[index]
    if (!marker || !look) return
    marker.setIcon(look.icon ? markerIcon(drawn, look.icon) : null)
    marker.setZIndex(look.zIndex)
    marker.setOpacity(look.opacity)
  })
  if (checkedCode === drawn.checkedCode) return
  drawn.checkedCode = checkedCode
  const checked = points.find((point) => point.code === checkedCode)
  if (checked && drawn.map.getBounds()?.contains(position(checked)) === false) drawn.map.panTo(position(checked))
}

const mount = (container: HTMLElement, options: MapOptions): MapHandle => {
  let drawn: Drawn | null = null
  let wanted: { points: readonly MapPoint[]; checkedCode: string | null } | null = null
  let finished = false
  let stopAuth: () => void = () => undefined

  const finish = (): void => {
    finished = true
    stopAuth()
    if (drawn) removeMarkers(drawn)
  }
  const fail = (): void => {
    if (finished) return
    finish()
    options.onError()
  }
  stopAuth = onAuthFailure(fail)

  loadGoogleMaps(options.apiKey, options.language, options.region).then((maps) => {
    if (finished) return
    try {
      drawn = { maps, map: new maps.Map(container, MAP_OPTIONS), markers: new Map(), key: "", checkedCode: null }
      if (wanted) draw(drawn, wanted.points, wanted.checkedCode, options.onSelect)
    } catch {
      fail()
    }
  }, fail)

  return {
    update(points, checkedCode) {
      wanted = { points, checkedCode }
      if (!drawn || finished) return
      try {
        draw(drawn, points, checkedCode, options.onSelect)
      } catch {
        fail()
      }
    },
    destroy: finish
  }
}

const mapModule: MapModule = { mount }
window.zippendoParcelShopMap = mapModule
