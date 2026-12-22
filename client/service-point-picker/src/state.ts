import { isRecord } from "./guards"
import type { PickerMap, PickerPoint, PickerRate, PickerSelection, SearchOutcome } from "./host"
import type { StringKey } from "./strings"

/** The two cards; each is also the key of its label text. */
export type DeliveryMethod = Extract<StringKey, "home" | "pickup">

export type PickerError = Extract<
  StringKey,
  "postcode_required" | "address_postcode_required" | "search_error" | "save_error"
>

export interface SearchResults {
  rates: PickerRate[]
  postalCode: string
  map: PickerMap | null
}

export interface PickerState {
  /** False until the host read the stored choice, so a stored choice never flashes the empty cards first. */
  ready: boolean
  /** The search answered `off`: the shop has not switched the feature on. */
  disabled: boolean
  /** The chosen card, in memory only: after a reload only a stored point selects a card (Pickup). */
  method: DeliveryMethod | null
  /** After a reload its point holds only what the host stored (on Shopify the label, as its name). */
  selection: PickerSelection | null
  /** The rate behind `selection`, known only when it was chosen during this page view. */
  selectionRate: string | null
  /** The view whose pickup window (or inline panel) is open; one at a time on the page. */
  panelView: string | null
  /** The card chosen before the window opened, restored when it closes without a point. */
  methodBeforePanel: DeliveryMethod | null
  countryCode: string
  postalCode: string
  searching: boolean
  results: SearchResults | null
  /** The checked point's `id`. */
  checkedCode: string | null
  saving: boolean
  error: PickerError | null
}

/** What a save stores through the host, and the rate name the hint shows afterwards. */
export interface ChosenPoint {
  selection: PickerSelection
  rate: string
}

/** A save: the window's "Use this service point", or a clear from the Home card or "Remove". */
export type SaveRequest = { intent: "choose"; chosen: ChosenPoint } | { intent: "home" | "remove" }

export type StatePatch = Partial<PickerState>

export const initialState = (countryCode: string): PickerState => ({
  ready: false,
  disabled: false,
  method: null,
  selection: null,
  selectionRate: null,
  panelView: null,
  methodBeforePanel: null,
  countryCode,
  postalCode: "",
  searching: false,
  results: null,
  checkedCode: null,
  saving: false,
  error: null
})

/** After the host read the stored choice: a stored point means Pickup; otherwise no card is selected. */
export const loaded = (selection: PickerSelection | null): StatePatch => ({
  ready: true,
  selection,
  method: selection ? "pickup" : null
})

export const panelOpened = (state: PickerState, viewId: string): StatePatch => ({
  method: "pickup",
  panelView: viewId,
  methodBeforePanel: state.panelView ? state.methodBeforePanel : state.method,
  error: null
})

/** Closed without a save: a stored point keeps Pickup, else the card chosen before comes back. */
export const panelClosed = (state: PickerState): StatePatch => ({
  panelView: null,
  method: state.selection ? "pickup" : state.methodBeforePanel,
  error: null
})

/** Home selects at once; a stored point is then cleared by a save with intent `home`. */
export const homeChosen = (): StatePatch => ({ method: "home", panelView: null, error: null })

/** An arrow key onto the Pickup card checks it and leaves the window shut; Space, Enter or a click opens it. */
export const pickupChecked = (): StatePatch => ({ method: "pickup", error: null })

/**
 * A `found` or `none` answer as the list both mounts draw: the rates `keep` lets through (every one without it), with
 * the stored point checked when the list shows it. `off` and `error` each mount handles itself.
 */
export const listedAnswer = (
  outcome: Extract<SearchOutcome, { kind: "found" | "none" }>,
  selection: PickerSelection | null,
  postalCode: string,
  keep?: (rate: PickerRate) => boolean
): { results: SearchResults; checkedCode: string | null } => {
  const { rates, map } = outcome.kind === "found" ? outcome : { rates: [], map: null }
  const listed = keep ? rates.filter(keep) : rates
  const current = selection ? findPoint(listed, selection.point.id) : null
  return { results: { rates: listed, postalCode, map }, checkedCode: current ? current.point.id : null }
}

export const searched = (state: PickerState, outcome: SearchOutcome, postalCode: string): StatePatch => {
  if (outcome.kind === "off") return { searching: false, disabled: true, panelView: null }
  if (outcome.kind === "error") return { searching: false, error: "search_error" }
  return { searching: false, ...listedAnswer(outcome, state.selection, postalCode) }
}

export const saveSucceeded = (request: SaveRequest): StatePatch => {
  if (request.intent === "choose") {
    const { selection, rate } = request.chosen
    return {
      saving: false,
      selection,
      selectionRate: rate,
      method: "pickup",
      panelView: null,
      checkedCode: selection.point.id
    }
  }
  return {
    saving: false,
    selection: null,
    selectionRate: null,
    method: request.intent === "home" ? "home" : null,
    panelView: null,
    checkedCode: null
  }
}

/** A failed clear from the Home card leaves the point stored, so Pickup stays selected. */
export const saveFailed = (request: SaveRequest): StatePatch =>
  request.intent === "home"
    ? { saving: false, error: "save_error", method: "pickup" }
    : { saving: false, error: "save_error" }

/** The rate and point behind a radio value. */
export const findPoint = (
  rates: readonly PickerRate[],
  id: string
): { rate: PickerRate; point: PickerPoint } | null => {
  for (const rate of rates) {
    const point = rate.points.find((candidate) => candidate.id === id)
    if (point) return { rate, point }
  }
  return null
}

/** The point a map pin checks: its own when the list shows it (a stale pin from an older search does not). */
export const checkedAfterPin = (state: Pick<PickerState, "results" | "checkedCode">, code: string): string | null =>
  state.results && findPoint(state.results.rates, code) ? code : state.checkedCode

export type PanelMode = "modal" | "inline"

/**
 * Native `showModal` gives the window its focus trap, Escape and backdrop. Without it (Safari before 15.4) the
 * same panel renders inline under the cards, with no map.
 */
export const panelMode = (dialogClass: { readonly prototype: unknown } | undefined): PanelMode => {
  const prototype = dialogClass?.prototype
  return isRecord(prototype) && typeof prototype.showModal === "function" ? "modal" : "inline"
}
