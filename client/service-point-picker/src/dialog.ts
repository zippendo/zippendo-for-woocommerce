import { ACTION, h, icon, KEY, replaceChildren } from "./dom"
import { swallowEscapeKeyup } from "./keys"
import type { MapColumn } from "./map-points"
import type { PanelParts } from "./panel"
import { backgroundBehind } from "./style"
import type { ViewContext } from "./ui"

/**
 * One view's pickup window. Built once and kept, so an open map survives re-renders; only the search, list and
 * actions parts are redrawn. It lives inside the picker's host: `showModal` lifts it into the top layer whatever
 * the cart drawer's overflow or transforms, and theme scripts that close the drawer on an outside click still
 * see clicks in the window as inside.
 */
export interface DialogParts {
  element: HTMLDialogElement
  search: HTMLElement
  map: HTMLElement
  list: HTMLElement
  actions: HTMLElement
  status: HTMLElement
}

export const createDialog = (viewId: string, context: ViewContext): DialogParts => {
  const t = context.translate
  const titleId = `${viewId}-dialog-title`
  const search = h("div", { class: "zp-ps-panel__search" })
  const map = h("div", { class: "zp-ps-map" })
  const list = h("div", { class: "zp-ps-panel__list", [KEY]: "list" })
  const actions = h("div", { class: "zp-ps-panel__actions" })
  const status = h("p", { class: "zp-ps-sr", role: "status" })

  const element = document.createElement("dialog")
  element.className = "zp-ps-dialog"
  element.setAttribute("aria-labelledby", titleId)
  element.append(
    h("div", { class: "zp-ps-dialog__frame" }, [
      h("div", { class: "zp-ps-dialog__head" }, [
        h("h2", { class: "zp-ps-dialog__title", id: titleId }, [t("title")]),
        h(
          "button",
          { type: "button", class: "zp-ps-dialog__close", "aria-label": t("close"), [ACTION]: "close", [KEY]: "close" },
          [icon("close", "zp-ps-dialog__close-icon")]
        )
      ]),
      h("div", { class: "zp-ps-panel" }, [search, h("div", { class: "zp-ps-panel__map" }, [map]), list, actions]),
      status
    ])
  )

  // Theme cart drawers close on Escape too (Dawn listens for keyup on the drawer). An Escape pressed in the window
  // stays in it; the keyup of the one that closed it lands on the cards, outside, and is stopped on the document.
  const keepEscape = (event: KeyboardEvent): void => {
    if (event.key === "Escape") event.stopPropagation()
  }
  element.addEventListener("keydown", keepEscape)
  element.addEventListener("keyup", keepEscape)
  element.addEventListener("cancel", () => swallowEscapeKeyup(document))

  // The frame fills the dialog, so a click on the dialog itself landed on the backdrop. Pressing inside and
  // releasing outside (selecting text) targets the dialog too; only a press that started there closes.
  let pressedBackdrop = false
  element.addEventListener("pointerdown", (event) => {
    pressedBackdrop = event.target === element
  })
  element.addEventListener("click", (event) => {
    if (event.target === element && pressedBackdrop) element.close()
  })

  return { element, search, map, list, actions, status }
}

export const renderDialog = (dialog: DialogParts, parts: PanelParts, column: MapColumn): void => {
  replaceChildren(dialog.search, parts.search)
  replaceChildren(dialog.list, parts.list)
  replaceChildren(dialog.actions, parts.actions)
  dialog.element.setAttribute("data-map", column)
}

/** Opens or closes the window; it takes the background painted behind `host`, which the top layer drops. */
export const syncDialog = (dialog: DialogParts, open: boolean, host: Element): void => {
  const { element } = dialog
  if (open && !element.open) {
    const background = backgroundBehind(host)
    if (background) element.style.setProperty("--zp-ps-bg", background)
    else element.style.removeProperty("--zp-ps-bg")
    element.showModal()
  } else if (!open && element.open) {
    element.close()
  }
}
