import type { RenderOptions } from "./frame"
import type { InlinePickerOptions, PickerSelection, SearchOutcome } from "./host"
import {
  type Destination,
  type InlinePatch,
  type InlineRate,
  initialInlineState,
  inlineOpened,
  inlineSearched,
  isUnavailableRefusal,
  normalizeDestination,
  type SearchQuery,
  sameDestination,
  searchQuery
} from "./inline-state"
import { createInlineView, renderInline } from "./inline-view"
import { mapPointsFrom } from "./map-points"
import { createMapSlot } from "./map-slot"
import { checkedAfterPin, findPoint, panelMode } from "./state"
import { applyStyle } from "./style"
import type { InlineViewContext, ViewAction } from "./ui"
import { renderChecked, resultsAnnouncement, revealPoint } from "./view"

export type { Destination, InlineRate } from "./inline-state"
export { ENGLISH_STRINGS, INLINE_STRING_KEYS } from "./inline-strings"

export interface InlinePicker {
  /**
   * The checkout's selected rate when it is a service point rate, else null: the picker shows only under one. Another
   * service point rate drops a stored choice (its point belongs to the other rate); null keeps it for when the rate
   * comes back.
   */
  setRate(rate: InlineRate | null): void
  /**
   * The checkout's shipping address. The first one with a postcode is taken as the one a stored choice was made for;
   * a change after that drops the choice and searches again. Call it when the address settles (a field's `change`),
   * not on every key press.
   */
  setDestination(destination: Destination): void
  /**
   * The store refused the chosen point when the buyer went on (Magento's "Next"): it no longer offers it near the
   * address. The choice goes, the box asks for a point again, and the window lists the points afresh under the
   * `unavailable` notice until the next choice.
   */
  selectionUnavailable(): void
  /** Removes the picker; answers still in flight are ignored. */
  destroy(): void
}

let mounts = 0

/**
 * The picker under a selected service point rate in a checkout (WooCommerce, Magento): the chosen point, and a button
 * that opens the cards mount's window listing that rate's points near the checkout's address. The window has no
 * postcode field: the store checks a chosen point again against a fresh search for its shipping address, so a point
 * found near another postcode would be refused. Host writes go out in order, so a clear the checkout caused lands
 * after a save still in flight.
 */
export const mountInlinePicker = (element: Element, options: InlinePickerOptions): InlinePicker => {
  const { host, translate, locale, country = null, style, mapScriptUrl, accentButtonSelector } = options
  const context: InlineViewContext = {
    translate,
    locale,
    countries: [],
    mode: panelMode(typeof HTMLDialogElement === "undefined" ? undefined : HTMLDialogElement),
    mapAvailable: mapScriptUrl !== null,
    postcodeMaxLength: null
  }
  const state = initialInlineState()
  let destroyed = false
  let styled = false
  /** Only the latest search's answer counts. */
  let searchRun = 0
  let pendingQuery: string | null = null
  /** Bumped when the stored choice is dropped, so a save that started before it does not bring the choice back. */
  let generation = 0
  let writes: Promise<void> = Promise.resolve()
  /** The stored choice went stale before it loaded: the destination changed, or the store refused its point. */
  let staleBeforeLoad = false

  const view = createInlineView(`zp-ps-inline-${++mounts}`, context, {
    act: (action) => act(action),
    check: (code) => check(code),
    closed: () => closed()
  })

  const shown = (): boolean => state.ready && !state.disabled && state.rate !== null

  const update = (patch: InlinePatch, updateOptions: RenderOptions = {}): void => {
    Object.assign(state, patch)
    if (destroyed) return
    if (!shown()) {
      state.open = false
      if (view.dialog?.element.open) view.dialog.element.close()
      view.root.remove()
      return
    }
    if (view.root.parentNode !== element) {
      // On first show, not at mount: the checkout's own button may render after the picker mounts.
      if (!styled) applyStyle(element, style, accentButtonSelector)
      styled = true
      element.append(view.root)
    }
    renderInline(view, state, context, updateOptions)
    syncMap()
  }

  const write = (selection: PickerSelection | null): Promise<void> => {
    const next = writes.then(() => host.saveSelection(selection))
    writes = next.catch(() => undefined)
    return next
  }

  /**
   * The stored choice no longer fits the checkout. A failed clear is not shown: the store drops a point that no longer
   * matches its rate or address when the order is placed.
   */
  const dropChoice = (): InlinePatch => {
    generation++
    write(null).catch(() => undefined)
    return { selection: null }
  }

  /** A choice the buyer saw goes without their doing, so a screen reader says they must choose again. */
  const dropAnnouncement = (): RenderOptions => ({ announce: state.selection ? translate("choose_again") : null })

  const search = async (query: SearchQuery): Promise<void> => {
    const run = ++searchRun
    pendingQuery = query.key
    update({ searching: true, error: null }, { announce: state.open ? translate("searching") : null })
    const outcome = await host
      .search({ countryCode: query.countryCode, postalCode: query.postalCode })
      .catch((): SearchOutcome => ({ kind: "error" }))
    if (run !== searchRun) return
    pendingQuery = null
    const patch = inlineSearched(state, outcome, query)
    const announcement =
      outcome.kind === "error"
        ? translate("search_error")
        : outcome.kind === "off"
          ? null
          : resultsAnnouncement({ results: patch.results ?? null }, context)
    update(patch, { announce: state.open ? announcement : null })
  }

  /**
   * After the rate or the destination changed: a list for anything else goes, and the one now needed is fetched. Once
   * the store answered that service points are off, nothing is: the picker stays hidden and each search would cost the
   * store a call to Zippendo.
   */
  const refresh = (): void => {
    if (state.disabled) return
    const query = searchQuery(state)
    const patch: InlinePatch = {}
    if (state.results && state.results.query !== query?.key) Object.assign(patch, { results: null, checkedCode: null })
    if (pendingQuery !== null && pendingQuery !== query?.key) {
      searchRun++
      pendingQuery = null
      patch.searching = false
    }
    update(patch)
    if (query && state.results === null && pendingQuery === null) void search(query)
  }

  const loaded = (selection: PickerSelection | null): void => {
    if (destroyed) return
    const stale =
      selection !== null && (staleBeforeLoad || (state.rate !== null && selection.rateId !== state.rate.rateId))
    update({ ready: true, ...(stale ? dropChoice() : { selection }) })
    if (state.rate) refresh()
  }

  const check = (code: string | null): void => {
    state.checkedCode = code
    renderChecked(view, state)
    syncMap()
  }

  /** Shows the open window's map once a search answer carries one; loads the map script on first use. */
  const syncMap = (): void => {
    const { results } = state
    if (!mapScriptUrl || !view.dialog || !state.open || !results?.map) return
    const points = mapPointsFrom(results)
    if (points.length === 0) return
    view.map ??= createMapSlot(view.dialog.map, {
      scriptUrl: mapScriptUrl,
      language: locale,
      region: state.destination?.countryCode ?? country,
      onSelect: (code) => {
        check(checkedAfterPin(state, code))
        revealPoint(view, state.checkedCode)
      },
      onFail: () => update({})
    })
    view.map.show(results.map, points, state.checkedCode)
  }

  const open = (): void => {
    if (state.open) return
    const query = searchQuery(state)
    const patch = inlineOpened(state, query)
    update(patch, { focus: patch.checkedCode ? `point:${patch.checkedCode}` : null })
    if (query && state.results === null && pendingQuery === null) void search(query)
  }

  const close = (): void => {
    // Closing the dialog fires its `close` event, which lands in `closed` below like Escape does.
    if (view.dialog?.element.open) view.dialog.element.close()
    else closed()
  }

  const closed = (): void => {
    if (state.open) update({ open: false, error: null, unavailable: false }, { focus: "change" })
  }

  /**
   * The store refused the point as no longer offered near the address: the window stays open on a fresh list for the
   * same rate and address, and a stored choice of that point goes. Focus moves to the notice, since the button the
   * buyer pressed leaves with the old list. A buyer who closed the window during the save never sees that notice, so
   * it is announced instead.
   */
  const refused = (pointId: string): void => {
    const stored = state.selection?.point.id === pointId
    const windowOpen = state.open
    update(
      { saving: false, unavailable: true, results: null, checkedCode: null, ...(stored ? dropChoice() : {}) },
      windowOpen ? { focus: "unavailable" } : { announce: translate("unavailable") }
    )
    const query = searchQuery(state)
    if (query) void search(query)
  }

  const choose = async (): Promise<void> => {
    const { rate, results, checkedCode } = state
    const found = results && checkedCode ? findPoint(results.rates, checkedCode) : null
    if (!rate || !found || state.saving) return
    const selection: PickerSelection = { rateId: rate.rateId, point: found.point }
    const started = generation
    update({ saving: true, error: null, unavailable: false }, { announce: translate("saving") })
    try {
      await write(selection)
    } catch (rejection) {
      if (generation !== started) update({ saving: false })
      else if (isUnavailableRefusal(rejection)) refused(selection.point.id)
      else update({ saving: false, error: "save_error" }, { announce: translate("save_error") })
      return
    }
    if (generation !== started) {
      update({ saving: false })
      return
    }
    update(
      { saving: false, selection, open: false, checkedCode: selection.point.id },
      { focus: "summary", announce: translate("saved") }
    )
  }

  const act = (action: ViewAction): void => {
    if (action === "change") open()
    else if (action === "choose") void choose()
    else if (action === "close") close()
    else if (action === "search") {
      const query = searchQuery(state)
      if (query && pendingQuery === null) void search(query)
    }
  }

  host.loadSelection().then(loaded, () => loaded(null))

  return {
    setRate(rate) {
      if (destroyed) return
      if (rate === null) {
        update({ rate: null })
        return
      }
      const next: InlineRate = { rateId: rate.rateId, label: rate.label }
      if (next.rateId === state.rate?.rateId) {
        update({ rate: next })
        return
      }
      const drop = state.ready && (state.saving || (state.selection !== null && state.selection.rateId !== next.rateId))
      const announcement = drop ? dropAnnouncement() : {}
      update({ rate: next, open: false, error: null, unavailable: false, ...(drop ? dropChoice() : {}) }, announcement)
      refresh()
    },
    setDestination(destination) {
      if (destroyed) return
      const next = normalizeDestination(destination)
      const previous = state.destination
      if (sameDestination(previous, next)) return
      const moved = previous !== null && previous.postalCode !== ""
      if (moved && !state.ready) staleBeforeLoad = true
      const drop = moved && state.ready && (state.selection !== null || state.saving)
      const announcement = drop ? dropAnnouncement() : {}
      update({ destination: next, unavailable: false, ...(drop ? dropChoice() : {}) }, announcement)
      if (state.rate) refresh()
    },
    selectionUnavailable() {
      if (destroyed) return
      if (!state.ready) {
        staleBeforeLoad = true
        return
      }
      const held = state.selection !== null || state.saving
      update(
        { unavailable: true, results: null, checkedCode: null, error: null, ...(held ? dropChoice() : {}) },
        { announce: held ? translate("unavailable") : null, focus: state.open ? "unavailable" : null }
      )
      refresh()
    },
    destroy() {
      if (destroyed) return
      destroyed = true
      if (view.dialog?.element.open) view.dialog.element.close()
      view.map?.destroy()
      view.root.remove()
    }
  }
}
