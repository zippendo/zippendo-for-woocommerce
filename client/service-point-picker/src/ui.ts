import { ACTION, h, KEY } from "./dom"
import type { DeliveryMethod, PanelMode } from "./state"
import type { CardTranslate, Translate } from "./strings"

export interface ViewContext {
  translate: CardTranslate
  locale: string | null
  countries: readonly string[]
  mode: PanelMode
  /** The host gave the map script's URL; without it the window never shows a map. */
  mapAvailable: boolean
  /** The postcode field's `maxlength`; null sets none. */
  postcodeMaxLength: number | null
}

/** The inline mount's context: its box asks for texts the cards mount never shows. */
export interface InlineViewContext extends ViewContext {
  translate: Translate
}

export type ViewAction = "search" | "choose" | "change" | "remove" | "close"

const ACTIONS: readonly ViewAction[] = ["search", "choose", "change", "remove", "close"]

export const isAction = (value: string | null): value is ViewAction => ACTIONS.some((action) => action === value)

export const isMethod = (value: string | null): value is DeliveryMethod => value === "home" || value === "pickup"

export const actionButton = (
  label: string,
  action: ViewAction,
  options: { variant?: "primary" | "secondary" | "link"; busy?: boolean } = {}
): HTMLElement =>
  h(
    "button",
    {
      type: "button",
      class: options.variant === "link" ? "zp-ps-link" : `zp-ps-button zp-ps-button--${options.variant ?? "secondary"}`,
      [ACTION]: action,
      [KEY]: action,
      "aria-disabled": options.busy ? "true" : null
    },
    [label]
  )
