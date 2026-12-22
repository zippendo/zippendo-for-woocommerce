import { countryOptions } from "./format"
import type { RenderOptions } from "./frame"
import type { CardPickerOptions, SearchOutcome } from "./host"
import { mapPointsFrom } from "./map-points"
import { createMapSlot } from "./map-slot"
import {
  checkedAfterPin,
  type DeliveryMethod,
  findPoint,
  homeChosen,
  initialState,
  loaded,
  panelClosed,
  panelMode,
  panelOpened,
  pickupChecked,
  type SaveRequest,
  type StatePatch,
  saveFailed,
  saveSucceeded,
  searched
} from "./state"
import { applyStyle } from "./style"
import type { ViewAction, ViewContext } from "./ui"
import { createView, type PickerView, renderChecked, renderView, resultsAnnouncement, revealPoint } from "./view"

export interface Picker {
  /**
   * Renders the Home / Service point cards into `element` unless it already holds a picker; every picker on the page
   * shares one state.
   */
  mountCards(element: Element): void
}

interface UpdateOptions extends RenderOptions {
  /** The view whose control started the change: only it moves focus and announces. */
  view?: PickerView
}

const HOST_MARK = "data-zp-ps-mounted"

/**
 * The page's service point picker: one state shared by every mounted view (a cart page and its drawer can both
 * show one), with the host's store (on Shopify the cart attributes) as the only persistence — nothing goes to
 * localStorage. The chosen card lives in memory; a stored point is what makes it Pickup after a reload.
 */
export const createPicker = ({
  host,
  translate,
  locale,
  country = null,
  countries: shopCountries,
  style,
  mapScriptUrl,
  accentButtonSelector,
  postcodeMaxLength
}: CardPickerOptions): Picker => {
  const countries = countryOptions(country, shopCountries, locale)
  const context: ViewContext = {
    translate,
    locale,
    countries,
    mode: panelMode(typeof HTMLDialogElement === "undefined" ? undefined : HTMLDialogElement),
    mapAvailable: mapScriptUrl !== null,
    postcodeMaxLength: postcodeMaxLength ?? null
  }
  const state = initialState(countries[0] ?? "DK")
  const views: PickerView[] = []
  let loading = false
  let nextViewId = 0

  /** Drops the views a theme re-render detached; true when the open window was in one of them and is now closed. */
  const prune = (): boolean => {
    for (let index = views.length - 1; index >= 0; index--) {
      const view = views[index]
      if (view && !view.root.isConnected) {
        view.map?.destroy()
        views.splice(index, 1)
      }
    }
    if (!state.panelView || views.some((view) => view.id === state.panelView)) return false
    Object.assign(state, panelClosed(state))
    return true
  }

  const update = (patch: StatePatch, options: UpdateOptions = {}): void => {
    Object.assign(state, patch)
    prune()
    for (const view of views) {
      const own = view === options.view
      renderView(view, state, context, { focus: own ? options.focus : null, announce: own ? options.announce : null })
      syncMap(view)
    }
  }

  const check = (code: string | null): void => {
    state.checkedCode = code
    for (const view of views) {
      renderChecked(view, state)
      syncMap(view)
    }
  }

  /** Shows the open window's map once a search answer carries one; loads the map script on first use. */
  const syncMap = (view: PickerView): void => {
    const { results } = state
    if (!mapScriptUrl || !view.dialog || state.panelView !== view.id || !results?.map) return
    const points = mapPointsFrom(results)
    if (points.length === 0) return
    view.map ??= createMapSlot(view.dialog.map, {
      scriptUrl: mapScriptUrl,
      language: locale,
      region: country,
      onSelect: (code) => {
        check(checkedAfterPin(state, code))
        revealPoint(view, state.checkedCode)
      },
      onFail: () => update({})
    })
    view.map.show(results.map, points, state.checkedCode)
  }

  const load = (): void => {
    if (loading) return
    loading = true
    host.loadSelection().then(
      (selection) => update(loaded(selection)),
      () => update({ ready: true })
    )
  }

  const search = async (view: PickerView): Promise<void> => {
    const postalCode = state.postalCode.trim()
    if (!postalCode) {
      update({ error: "postcode_required" }, { view, focus: "postcode", announce: translate("postcode_required") })
      return
    }
    if (state.searching) return
    update({ searching: true, error: null }, { view, announce: translate("searching") })

    const outcome = await host
      .search({ countryCode: state.countryCode, postalCode })
      .catch((): SearchOutcome => ({ kind: "error" }))
    const patch = searched(state, outcome, postalCode)
    const announcement =
      outcome.kind === "found" || outcome.kind === "none"
        ? resultsAnnouncement({ results: patch.results ?? null }, context)
        : outcome.kind === "error"
          ? translate("search_error")
          : null
    update(patch, { view, announce: announcement })
  }

  const save = async (view: PickerView, request: SaveRequest): Promise<void> => {
    if (state.saving) return
    const choosing = request.intent === "choose"
    update({ saving: true, error: null }, { view, announce: choosing ? translate("saving") : null })
    try {
      await host.saveSelection(request.intent === "choose" ? request.chosen.selection : null)
    } catch {
      update(saveFailed(request), { view, announce: translate("save_error") })
      return
    }
    const focus = choosing ? "summary" : request.intent === "remove" ? "method:pickup" : null
    update(saveSucceeded(request), { view, focus, announce: translate(choosing ? "saved" : "removed") })
  }

  const choose = (view: PickerView): void => {
    const found = state.results && state.checkedCode ? findPoint(state.results.rates, state.checkedCode) : null
    if (!found) return
    const { point, rate } = found
    void save(view, { intent: "choose", chosen: { selection: { rateId: rate.rateId, point }, rate: rate.label } })
  }

  const openPanel = (view: PickerView): void => {
    if (state.panelView !== view.id) update(panelOpened(state, view.id), { view, focus: "postcode" })
  }

  const closePanel = (view: PickerView): void => {
    // Closing the dialog fires its `close` event, which lands in `panelClosed` below like Escape does.
    if (view.dialog?.element.open) view.dialog.element.close()
    else panelClosedBy(view)
  }

  const panelClosedBy = (view: PickerView): void => {
    if (state.panelView !== view.id) return
    const patch = panelClosed(state)
    update(patch, { view, focus: state.selection ? "change" : `method:${patch.method ?? "pickup"}` })
  }

  const chooseMethod = (method: DeliveryMethod, view: PickerView, { byArrowKey }: { byArrowKey: boolean }): void => {
    if (state.saving) {
      // Puts the card the browser just checked back to the one that still holds.
      update({})
      return
    }
    if (method === "pickup") {
      // Moving through a radio group must not change context (WCAG 3.2.2): an arrow key never opens the window.
      if (!byArrowKey) openPanel(view)
      else if (state.method !== "pickup") update(pickupChecked(), { view })
      return
    }
    if (state.method === "home") return
    const clearing = state.selection !== null
    update(homeChosen(), { view })
    if (clearing) void save(view, { intent: "home" })
  }

  const act = (action: ViewAction, view: PickerView): void => {
    if (action === "search") void search(view)
    else if (action === "choose") choose(view)
    else if (action === "change") openPanel(view)
    else if (action === "remove") void save(view, { intent: "remove" })
    else closePanel(view)
  }

  const handlers = {
    act,
    chooseMethod,
    check,
    setCountry: (country: string) => {
      state.countryCode = country
    },
    setPostalCode: (value: string) => {
      state.postalCode = value
    },
    panelClosed: panelClosedBy
  }

  return {
    mountCards(element) {
      if (element.hasAttribute(HOST_MARK)) return
      element.setAttribute(HOST_MARK, "")
      applyStyle(element, style, accentButtonSelector)
      // A drawer re-render mounts a new view; the detached one goes now, not at the buyer's next action.
      const closedWindow = prune()
      const view = createView(element, `zp-ps-${++nextViewId}`, context, handlers)
      views.push(view)
      if (closedWindow) update({})
      else renderView(view, state, context)
      load()
    }
  }
}
