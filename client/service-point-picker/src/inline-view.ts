import { createDialog } from "./dialog"
import { type Child, h, KEY, replaceChildren } from "./dom"
import { interpolate, visibleResults } from "./format"
import { actionAt, type FrameView, type RenderOptions, renderFrame } from "./frame"
import type { InlineState } from "./inline-state"
import { actionsPart, listPart } from "./panel"
import { pointAddress } from "./point-text"
import { actionButton, type InlineViewContext, type ViewAction } from "./ui"

export interface InlineHandlers {
  act(action: ViewAction): void
  check(code: string): void
  /** The window closed by Escape, its close button or the backdrop. */
  closed(): void
}

export interface InlineView extends FrameView {
  /** The chosen point and the button that opens the window. */
  box: HTMLElement
  /** Without `showModal` the window's panel renders here, under the box. */
  panel: HTMLElement
}

export const createInlineView = (id: string, context: InlineViewContext, handlers: InlineHandlers): InlineView => {
  const box = h("div", { class: "zp-ps-checkout__box" })
  const panel = h("div", { class: "zp-ps-checkout__panel" })
  const status = h("p", { class: "zp-ps-sr", role: "status" })
  const dialog = context.mode === "modal" ? createDialog(id, context) : null
  const root = h("div", { class: "zp-ps zp-ps-checkout", role: "group" }, [
    box,
    panel,
    status,
    dialog ? dialog.element : null
  ])
  const view: InlineView = { id, root, box, panel, status, dialog, map: null, listedResults: null }

  root.addEventListener("click", (event) => {
    const action = actionAt(event.target)
    if (action) handlers.act(action)
  })
  // Kept from bubbling, as on the cart page: the checkout's own form listeners (field validation, totals updates)
  // are not meant for the picker's radios.
  root.addEventListener("input", (event) => event.stopPropagation())
  root.addEventListener("change", (event) => {
    event.stopPropagation()
    const { target } = event
    if (target instanceof HTMLInputElement && target.type === "radio") handlers.check(target.value)
  })
  dialog?.element.addEventListener("close", () => handlers.closed())
  return view
}

/**
 * The chosen point and the button that opens the window. With nothing chosen and nothing found near the address, the
 * box says so instead: the window would only repeat it, and the buyer's way on is another shipping method.
 */
const boxSection = (state: InlineState, context: InlineViewContext): Child[] => {
  const t = context.translate
  const point = state.selection?.point ?? null
  const address = point ? pointAddress(point, { postalCode: true }) : ""
  const nothingNear = !point && state.results !== null && visibleResults(state.results.rates).count === 0
  return [
    point &&
      h("div", { class: "zp-ps-checkout__point" }, [
        h("p", { class: "zp-ps-checkout__name", tabindex: "-1", [KEY]: "summary" }, [
          h("span", { class: "zp-ps-sr" }, [`${t("selected")} `]),
          point.name
        ]),
        address && h("p", { class: "zp-ps-checkout__address" }, [address])
      ]),
    nothingNear && state.results
      ? h("p", { class: "zp-ps-empty" }, [interpolate(t("no_results"), { postcode: state.results.postalCode })])
      : actionButton(t(point ? "change" : "choose_point"), "change", {
          variant: point ? "link" : "secondary",
          busy: state.saving
        }),
    state.error === "save_error" && !state.open && h("p", { class: "zp-ps-error" }, [t("save_error")])
  ]
}

/** Above the list. No search fields: the checkout's address is the search, so only progress and failures show. */
const statusPart = (state: InlineState, context: InlineViewContext): Child[] => {
  const t = context.translate
  const refused =
    state.unavailable && h("p", { class: "zp-ps-error", tabindex: "-1", [KEY]: "unavailable" }, [t("unavailable")])
  if (state.searching) return [refused, h("p", { class: "zp-ps-intro" }, [t("searching")])]
  if (state.error === "search_error") {
    return [
      refused,
      h("p", { class: "zp-ps-error" }, [t("search_error")]),
      h("div", { class: "zp-ps-actions" }, [actionButton(t("search"), "search")])
    ]
  }
  if (state.error === "address_postcode_required") {
    return [h("p", { class: "zp-ps-error" }, [t("address_postcode_required")])]
  }
  return [refused]
}

/** Safari before 15.6 and Firefox before 103 open a window modally but cannot match `:modal`. */
const isModal = (element: HTMLDialogElement): boolean => {
  try {
    return element.matches(":modal")
  } catch {
    return true
  }
}

/**
 * A page script that moves the picker's element while the window is open (WooCommerce's classic checkout redraws the
 * order review the picker sits in) takes the window out of the top layer: it stays open, but the page behind it is
 * live again. Removing `open` fires no `close`, so the picker does not read it as the buyer closing the window, and
 * the render after it shows the window modally again.
 */
const releaseMovedWindow = (element: HTMLDialogElement): void => {
  if (element.open && element.isConnected && !isModal(element)) element.removeAttribute("open")
}

/** Re-renders the view from `state`: the box, then the shared window (`renderFrame`). */
export const renderInline = (
  view: InlineView,
  state: InlineState,
  context: InlineViewContext,
  options: RenderOptions = {}
): void => {
  if (view.dialog) releaseMovedWindow(view.dialog.element)
  renderFrame(view, state.results, context, options, () => {
    if (state.rate) view.root.setAttribute("aria-label", state.rate.label || context.translate("title"))
    replaceChildren(view.box, boxSection(state, context))
    return {
      parts: state.open
        ? {
            search: statusPart(state, context),
            list: listPart(view.id, state, context),
            actions: actionsPart(state, context)
          }
        : null,
      slot: { container: view.panel, before: [] }
    }
  })
}
