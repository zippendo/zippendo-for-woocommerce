import { CHECKOUT_MARKER_PX } from "../marker"
import type { MapPoint } from "./contract"

const CHECKED_SCALE = 1.25
const DIMMED_OPACITY = 0.7

export interface PinIcon {
  url: string
  width: number
  height: number
  /** The droplet's tip, which sits on the point's coordinates. */
  anchorX: number
  anchorY: number
}

export interface PinLook {
  icon: PinIcon | null
  zIndex: number
  opacity: number
}

/**
 * How each pin looks: the carrier pin (the checkout picker's droplet, same size) anchored at its tip, or Google's
 * default marker without one. The checked pin is larger and on top, the others dimmed; the nearest point is on top
 * of the unchecked ones because the list starts with it.
 */
export const pinLooks = (points: readonly MapPoint[], checkedCode: string | null): PinLook[] => {
  const anyChecked = points.some((point) => point.code === checkedCode)
  return points.map((point, index) => {
    const checked = point.code === checkedCode
    const scale = checked ? CHECKED_SCALE : 1
    const width = Math.round(CHECKOUT_MARKER_PX.width * scale)
    const height = Math.round(CHECKOUT_MARKER_PX.height * scale)
    return {
      icon: point.icon ? { url: point.icon, width, height, anchorX: Math.round(width / 2), anchorY: height } : null,
      zIndex: checked ? points.length + 1 : points.length - index,
      opacity: anyChecked && !checked ? DIMMED_OPACITY : 1
    }
  })
}

/** Equal for the same pins in the same places: the map redraws and refits only when this changes. */
export const pointsKey = (points: readonly MapPoint[]): string =>
  points.map((point) => `${point.code}@${point.lat},${point.lng}`).join("\n")
