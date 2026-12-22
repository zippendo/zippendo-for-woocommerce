import { type Child, FORMLESS, h, icon, KEY, METHOD } from "./dom"
import { interpolate } from "./format"
import { pointAddress } from "./point-text"
import type { DeliveryMethod, PickerState } from "./state"
import { actionButton, type ViewContext } from "./ui"

/** The stored point as the Pickup card shows it; after a reload only what the host stored (on Shopify, no address). */
const storedPoint = (state: PickerState): { name: string; address: string } | null => {
  if (!state.selection) return null
  const { point } = state.selection
  return { name: point.name, address: pointAddress(point, { postalCode: true }) }
}

const chosenPoint = (state: PickerState, context: ViewContext): HTMLElement | null => {
  const point = state.method === "pickup" ? storedPoint(state) : null
  if (!point) return null
  const t = context.translate
  return h("div", { class: "zp-ps-card__point" }, [
    h("p", { class: "zp-ps-card__name", tabindex: "-1", [KEY]: "summary" }, [
      h("span", { class: "zp-ps-sr" }, [`${t("selected")} `]),
      point.name
    ]),
    point.address && h("p", { class: "zp-ps-card__address" }, [point.address]),
    h("p", { class: "zp-ps-card__actions" }, [
      actionButton(t("change"), "change", { variant: "link", busy: state.saving }),
      actionButton(t("remove"), "remove", { variant: "link", busy: state.saving })
    ])
  ])
}

const card = (
  viewId: string,
  method: DeliveryMethod,
  state: PickerState,
  context: ViewContext,
  extra: Child
): HTMLElement => {
  const id = `${viewId}-${method}`
  const checked = state.method === method
  return h("div", { class: `zp-ps-card${checked ? " zp-ps-card--checked" : ""}` }, [
    h("input", {
      type: "radio",
      id,
      name: `${viewId}-method`,
      value: method,
      class: "zp-ps-card__radio",
      form: FORMLESS,
      checked,
      [METHOD]: method,
      [KEY]: `method:${method}`
    }),
    h("label", { for: id, class: "zp-ps-card__label" }, [
      icon(method === "home" ? "home" : "pin", "zp-ps-card__icon"),
      h("span", {}, [context.translate(method)])
    ]),
    extra
  ])
}

/** Home delivery and Pickup point as radio cards; the Pickup card shows the stored point. */
export const cardsSection = (viewId: string, state: PickerState, context: ViewContext): Child[] => [
  card(viewId, "home", state, context, null),
  card(viewId, "pickup", state, context, chosenPoint(state, context))
]

/** Under the cards: what to do at checkout, and a save from the cards that failed. */
export const cardsNotes = (state: PickerState, context: ViewContext): Child[] => {
  const t = context.translate
  const checkoutHint = state.selectionRate
    ? interpolate(t("checkout_hint_rate"), { rate: state.selectionRate })
    : t("checkout_hint")
  return [
    state.method === "home" && h("p", { class: "zp-ps-hint" }, [t("home_hint")]),
    state.method === "pickup" && state.selection !== null && h("p", { class: "zp-ps-hint" }, [checkoutHint]),
    state.error === "save_error" && state.panelView === null && h("p", { class: "zp-ps-error" }, [t("save_error")])
  ]
}
