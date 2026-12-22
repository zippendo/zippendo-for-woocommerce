import { type DialogParts, renderDialog, syncDialog } from "./dialog"
import { ACTION, type Child, findByKey, KEY, replaceChildren } from "./dom"
import { mapColumn } from "./map-points"
import type { MapSlot } from "./map-slot"
import { inlinePanel, type PanelParts } from "./panel"
import type { SearchResults } from "./state"
import { isAction, type ViewAction, type ViewContext } from "./ui"

/**
 * What the cards mount (`view.ts`) and the checkout mount (`inline-view.ts`) share around their own content: the
 * pickup window or, without `showModal`, the panel in the page, and the focus, scroll position and announcements
 * kept across a re-render. A fix to one mount's window reaches the other through here.
 */
export interface FrameView {
  id: string
  root: HTMLElement
  status: HTMLElement
  /** Null without `showModal`: the panel then renders in the mount's own slot. */
  dialog: DialogParts | null
  map: MapSlot | null
  /** The results the list was last drawn from, so a redraw of the same list keeps its scroll position. */
  listedResults: SearchResults | null
}

export interface RenderOptions {
  /** Where focus moves (the result of this view's own action); without it, it stays on the control that had it. */
  focus?: string | null
  /** For the polite status region the buyer can hear. */
  announce?: string | null
}

/** A mount's own content, drawn by `renderFrame`'s caller. */
export interface FrameContent {
  /** The window's parts; null keeps it shut. */
  parts: PanelParts | null
  /** Where the panel goes without `showModal`, after `before`; with a window, `before` alone. */
  slot: { container: HTMLElement; before: Child[] }
}

export const focusedKey = (view: Pick<FrameView, "root">): string | null => {
  const active = document.activeElement
  return active && view.root.contains(active) ? active.getAttribute(KEY) : null
}

export const announce = (view: Pick<FrameView, "dialog" | "status">, text: string | null | undefined): void => {
  if (!text) return
  // Outside an open modal window everything is inert, its live region included.
  const region = view.dialog?.element.open ? view.dialog.status : view.status
  // Cleared first so the same message twice in a row is announced again.
  region.textContent = ""
  window.setTimeout(() => {
    region.textContent = text
  }, 100)
}

/** The action of the control a click landed in, unless that control is disabled. */
export const actionAt = (target: EventTarget | null): ViewAction | null => {
  const control = target instanceof Element ? target.closest(`[${ACTION}]`) : null
  const action = control?.getAttribute(ACTION) ?? null
  return control && isAction(action) && control.getAttribute("aria-disabled") !== "true" ? action : null
}

/**
 * Re-renders a view: `draw` replaces the mount's own content and says what the window shows. Focus and the list's
 * scroll position are read before `draw` replaces the elements holding them, and put back after.
 */
export const renderFrame = (
  view: FrameView,
  results: SearchResults | null,
  context: ViewContext,
  options: RenderOptions,
  draw: () => FrameContent
): void => {
  const key = options.focus ?? focusedKey(view)
  const sameList = view.listedResults === results
  const scrollTop = sameList ? (findByKey(view.root, "list")?.scrollTop ?? 0) : 0

  const { parts, slot } = draw()
  const { container, before } = slot
  if (view.dialog) {
    replaceChildren(container, before)
    if (parts) {
      const column = mapColumn(results, {
        modal: true,
        available: context.mapAvailable,
        failed: view.map?.failed ?? false
      })
      renderDialog(view.dialog, parts, column)
    }
    syncDialog(view.dialog, parts !== null, view.root)
  } else {
    replaceChildren(container, [...before, parts && inlinePanel(parts)])
  }

  if (parts) {
    view.listedResults = results
    const list = findByKey(view.root, "list")
    if (list && scrollTop > 0) list.scrollTop = scrollTop
  }
  if (key) findByKey(view.root, key)?.focus()
  announce(view, options.announce)
}
