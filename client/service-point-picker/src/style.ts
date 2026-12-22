import { isFiniteNumber, isRecord } from "./guards"

/** The merchant's look settings (on Shopify the theme editor's `accent_color` and `corner_radius`, on both blocks). */
export interface PickerStyle {
  /**
   * A hex colour, as Shopify renders a colour setting (eight digits when it has transparency); null (the setting left
   * empty) takes the colours of the shop's own button (`PickerOptions.accentButtonSelector`; on Shopify the theme's
   * checkout button), so the box fits light and dark themes alike.
   */
  accent: string | null
  /** Corner radius in px. */
  radius: number
}

export const DEFAULT_STYLE: PickerStyle = { accent: null, radius: 12 }

const MAX_RADIUS = 24
const HEX = /^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i

type Channels = readonly [number, number, number]

/** Red, green and blue (0-255) of a hex colour; null for anything else. */
export const colorChannels = (color: string): Channels | null => {
  if (!HEX.test(color)) return null
  const digits = color.slice(1)
  const full = digits.length <= 4 ? digits.replace(/./g, "$&$&") : digits
  const channel = (index: number): number => Number.parseInt(full.slice(index * 2, index * 2 + 2), 16)
  return [channel(0), channel(1), channel(2)]
}

const linear = (channel: number): number => {
  const value = channel / 255
  return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4
}

/**
 * Text colour for a filled accent button: near-black on a light accent, white on a dark one. 0.179 is the
 * relative luminance where black and white text have equal WCAG contrast.
 */
export const accentText = (accent: string): string => {
  const channels = colorChannels(accent)
  if (!channels) return "#ffffff"
  const [red, green, blue] = channels
  const luminance = 0.2126 * linear(red) + 0.7152 * linear(green) + 0.0722 * linear(blue)
  return luminance > 0.179 ? "#111111" : "#ffffff"
}

/** The host's `style` setting; anything missing or malformed falls back to the defaults (Shopify's theme editor shows them). */
export const parsePickerStyle = (value: unknown): PickerStyle => {
  if (!isRecord(value)) return DEFAULT_STYLE
  const accent = typeof value.accent === "string" ? value.accent.trim() : ""
  return {
    accent: colorChannels(accent) ? accent : null,
    radius: isFiniteNumber(value.radius)
      ? Math.min(Math.max(Math.round(value.radius), 0), MAX_RADIUS)
      : DEFAULT_STYLE.radius
  }
}

const TRANSPARENT = /^transparent$|[,/]\s*0(?:\.0*)?%?\s*\)$/i

const isPainted = (color: string): boolean => color.trim() !== "" && !TRANSPARENT.test(color.trim())

/** A button's colours as the accent pair, or null when it paints no background (an outlined button). */
export const themeAccent = (background: string, text: string): { accent: string; text: string } | null =>
  isPainted(background) && isPainted(text) ? { accent: background.trim(), text: text.trim() } : null

/**
 * The custom properties `picker.css` reads, set on each host. `theme` is the shop button's pair, used when the
 * merchant left the accent empty; without either the CSS falls back to near-black.
 */
export const styleProperties = (
  style: PickerStyle,
  theme: { accent: string; text: string } | null = null
): Record<string, string> => {
  const accent = style.accent ? { accent: style.accent, text: accentText(style.accent) } : theme
  return {
    "--zp-radius": `${style.radius}px`,
    ...(accent ? { "--zp-accent": accent.accent, "--zp-accent-text": accent.text } : {})
  }
}

const buttonAccent = (selector: string | undefined): { accent: string; text: string } | null => {
  const button = selector ? document.querySelector(selector) : null
  if (!button) return null
  const computed = window.getComputedStyle(button)
  return themeAccent(computed.backgroundColor, computed.color)
}

export const applyStyle = (host: Element, style: PickerStyle, accentButtonSelector?: string): void => {
  if (!(host instanceof HTMLElement)) return
  const properties = styleProperties(style, style.accent ? null : buttonAccent(accentButtonSelector))
  for (const [property, value] of Object.entries(properties)) host.style.setProperty(property, value)
}

/** The first painted colour of computed `background-color`s listed from an element up to the root. */
export const firstPaintedBackground = (colors: readonly string[]): string | null => colors.find(isPainted) ?? null

/**
 * The colour behind `element`, for the pickup window: a modal dialog sits in the top layer, so it inherits the
 * theme's text colour but not the background its cart drawer or section paints. Null leaves the CSS fallback.
 */
export const backgroundBehind = (element: Element): string | null => {
  const colors: string[] = []
  for (let node: Element | null = element; node; node = node.parentElement) {
    colors.push(window.getComputedStyle(node).backgroundColor)
  }
  return firstPaintedBackground(colors)
}
