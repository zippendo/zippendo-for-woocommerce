import { cardsNotes, cardsSection } from "./cards"
import { createDialog } from "./dialog"
import { ACTION, h, METHOD, replaceChildren } from "./dom"
import { interpolate, resultsKey, visibleResults } from "./format"
import { actionAt, type FrameView, type RenderOptions, renderFrame } from "./frame"
import { arrowKeyTracker } from "./keys"
import { panelParts } from "./panel"
import type { DeliveryMethod, PickerState } from "./state"
import { isMethod, type ViewAction, type ViewContext } from "./ui"

export interface ViewHandlers {
  act(action: ViewAction, view: PickerView): void
  /** A card was checked or activated: by a click, Space or Enter, or (`byArrowKey`) by moving through the group. */
  chooseMethod(method: DeliveryMethod, view: PickerView, options: { byArrowKey: boolean }): void
  check(code: string): void
  setCountry(country: string): void
  setPostalCode(value: string): void
  /** The window closed by Escape, its close button or the backdrop. */
  panelClosed(view: PickerView): void
}

export interface PickerView extends FrameView {
  cards: HTMLElement
  /** The cards' hints; without `showModal` the panel renders here too, after them. */
  notes: HTMLElement
}

const POINT_RADIO = `input[type="radio"]:not([${METHOD}])`

export const createView = (host: Element, id: string, context: ViewContext, handlers: ViewHandlers): PickerView => {
  const title = h("p", { class: "zp-ps-title", id: `${id}-title` }, [context.translate("delivery_title")])
  const cards = h("div", { class: "zp-ps-cards" })
  const notes = h("div", { class: "zp-ps-notes" })
  const status = h("p", { class: "zp-ps-sr", role: "status" })
  const dialog = context.mode === "modal" ? createDialog(id, context) : null
  const root = h("div", { class: "zp-ps", role: "group", "aria-labelledby": `${id}-title`, hidden: true }, [
    title,
    cards,
    notes,
    status,
    dialog ? dialog.element : null
  ])
  host.append(root)
  const view: PickerView = { id, root, cards, notes, status, dialog, map: null, listedResults: null }
  const arrowKey = arrowKeyTracker(root)

  root.addEventListener("click", (event) => {
    const { target } = event
    if (target instanceof HTMLInputElement && target.type === "radio") {
      // Fires for a click, Space (Pickup takes Space and Enter on keydown below) and arrow keys alike; a click on the
      // already chosen Pickup card reopens the window.
      const method = target.getAttribute(METHOD)
      if (isMethod(method)) handlers.chooseMethod(method, view, { byArrowKey: arrowKey() })
      return
    }
    const action = actionAt(target)
    if (action) handlers.act(action, view)
  })
  root.addEventListener("keydown", (event) => {
    const { target } = event
    if (!(target instanceof HTMLInputElement)) return
    if (event.key === "Enter" && target.type === "text") {
      event.preventDefault()
      handlers.act("search", view)
    } else if ((event.key === "Enter" || event.key === " ") && target.getAttribute(METHOD) === "pickup") {
      // Chrome fires no click for Space on a radio that is already checked, as Pickup is after an arrow key.
      // Prevented, so the key does not land in the postcode field the window focuses.
      event.preventDefault()
      handlers.chooseMethod("pickup", view, { byArrowKey: false })
    }
  })
  // Kept from bubbling: some themes re-submit the cart on any input or change event inside the cart form.
  root.addEventListener("input", (event) => {
    event.stopPropagation()
    if (event.target instanceof HTMLInputElement && event.target.type === "text") {
      handlers.setPostalCode(event.target.value)
    }
  })
  root.addEventListener("change", (event) => {
    event.stopPropagation()
    const { target } = event
    if (target instanceof HTMLSelectElement) handlers.setCountry(target.value)
    else if (target instanceof HTMLInputElement && target.type === "radio") {
      const method = target.getAttribute(METHOD)
      if (isMethod(method)) handlers.chooseMethod(method, view, { byArrowKey: arrowKey() })
      else handlers.check(target.value)
    }
  })
  dialog?.element.addEventListener("close", () => handlers.panelClosed(view))
  return view
}

/** Re-renders the view from `state`: the cards and their hints, then the shared window (`renderFrame`). */
export const renderView = (
  view: PickerView,
  state: PickerState,
  context: ViewContext,
  options: RenderOptions = {}
): void =>
  renderFrame(view, state.results, context, options, () => {
    view.root.hidden = !state.ready || state.disabled
    const panelHere = state.panelView === view.id && !view.root.hidden
    replaceChildren(view.cards, cardsSection(view.id, state, context))
    return {
      parts: panelHere ? panelParts(view.id, state, context) : null,
      slot: { container: view.notes, before: cardsNotes(state, context) }
    }
  })

/** Mirrors a checked point into the view without re-rendering, so arrow keys keep moving through the group. */
export const renderChecked = (
  view: Pick<PickerView, "root">,
  state: Pick<PickerState, "checkedCode" | "saving">
): void => {
  for (const radio of Array.from(view.root.querySelectorAll(POINT_RADIO))) {
    if (!(radio instanceof HTMLInputElement)) continue
    radio.checked = radio.value === state.checkedCode
    radio.closest(".zp-ps-point")?.classList.toggle("zp-ps-point--checked", radio.checked)
  }
  for (const element of Array.from(view.root.querySelectorAll(`[${ACTION}="choose"]`))) {
    if (state.checkedCode && !state.saving) element.removeAttribute("aria-disabled")
    else element.setAttribute("aria-disabled", "true")
  }
}

/** Scrolls the list to a point whose map pin was clicked. */
export const revealPoint = (view: Pick<PickerView, "root">, code: string | null): void => {
  const radio = Array.from(view.root.querySelectorAll(POINT_RADIO)).find(
    (element) => element instanceof HTMLInputElement && element.value === code
  )
  const smooth = !window.matchMedia("(prefers-reduced-motion: reduce)").matches
  radio?.closest(".zp-ps-point")?.scrollIntoView({ block: "nearest", behavior: smooth ? "smooth" : "auto" })
}

/** Results count or "nothing found", for the status region after a search. */
export const resultsAnnouncement = (state: Pick<PickerState, "results">, context: ViewContext): string | null => {
  if (!state.results) return null
  const { count } = visibleResults(state.results.rates)
  return count > 0
    ? interpolate(context.translate(resultsKey(count, context.locale)), { count })
    : interpolate(context.translate("no_results"), { postcode: state.results.postalCode })
}
