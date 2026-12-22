import { isRecord } from "./guards"
import type { PickerSelection, SearchOutcome } from "./host"
import { findPoint, listedAnswer, type PickerError, type SearchResults } from "./state"

/** The checkout's selected rate, when it is a service point rate. */
export interface InlineRate {
  rateId: string
  /** The rate's name as the checkout shows it: the picker's accessible name. */
  label: string
}

/** The checkout's shipping address, as far as a search needs it. */
export interface Destination {
  countryCode: string
  postalCode: string
}

/** The search the current rate and destination need; `key` names the pair. */
export interface SearchQuery extends Destination {
  key: string
  rateId: string
}

export interface InlineResults extends SearchResults {
  /** The `SearchQuery.key` it answers: after a change of rate or destination it is no longer the list to show. */
  query: string
}

export interface InlineState {
  /** False until the host read the stored choice, so a stored choice never flashes the empty box first. */
  ready: boolean
  /** The search answered `off`: the shop has not switched service points on. */
  disabled: boolean
  rate: InlineRate | null
  destination: Destination | null
  selection: PickerSelection | null
  /** The window (or, without `showModal`, the panel under the box) is open. */
  open: boolean
  searching: boolean
  results: InlineResults | null
  /** The checked point's `id`. */
  checkedCode: string | null
  saving: boolean
  error: PickerError | null
  /** The store refused the point last chosen as no longer offered; shown above the fresh list until the next choice. */
  unavailable: boolean
}

export type InlinePatch = Partial<InlineState>

export const initialInlineState = (): InlineState => ({
  ready: false,
  disabled: false,
  rate: null,
  destination: null,
  selection: null,
  open: false,
  searching: false,
  results: null,
  checkedCode: null,
  saving: false,
  error: null,
  unavailable: false
})

/**
 * A `saveSelection` rejection that says the store no longer offers the point: any object (an `Error` too) whose
 * `reason` is `"unavailable"`. Any other rejection is the retryable save error.
 */
export const isUnavailableRefusal = (rejection: unknown): boolean =>
  isRecord(rejection) && rejection.reason === "unavailable"

/** Trimmed, the country upper-cased; the postcode keeps its inner spaces, as the store compares it. */
export const normalizeDestination = ({ countryCode, postalCode }: Destination): Destination => ({
  countryCode: countryCode.trim().toUpperCase(),
  postalCode: postalCode.trim()
})

export const sameDestination = (a: Destination | null, b: Destination): boolean =>
  a !== null && a.countryCode === b.countryCode && a.postalCode === b.postalCode

/** Null while the rate or the postcode is missing. */
export const searchQuery = ({ rate, destination }: Pick<InlineState, "rate" | "destination">): SearchQuery | null => {
  if (!rate || !destination || destination.postalCode === "") return null
  const { countryCode, postalCode } = destination
  return { key: JSON.stringify([rate.rateId, countryCode, postalCode]), rateId: rate.rateId, countryCode, postalCode }
}

/**
 * A search answer narrowed to the query's rate (the checkout already chose the carrier and product), with the
 * stored point checked when the answer lists it.
 */
export const inlineSearched = (
  state: Pick<InlineState, "selection">,
  outcome: SearchOutcome,
  query: SearchQuery
): InlinePatch => {
  if (outcome.kind === "off") return { searching: false, disabled: true, open: false }
  if (outcome.kind === "error") return { searching: false, error: "search_error" }
  const { results, checkedCode } = listedAnswer(
    outcome,
    state.selection,
    query.postalCode,
    (rate) => rate.rateId === query.rateId
  )
  return { searching: false, error: null, results: { ...results, query: query.key }, checkedCode }
}

/** Opening the window checks the stored point when the list shows it; without a postcode there is nothing to list. */
export const inlineOpened = (
  state: Pick<InlineState, "selection" | "results">,
  query: SearchQuery | null
): InlinePatch => {
  const stored = state.selection && state.results ? findPoint(state.results.rates, state.selection.point.id) : null
  return { open: true, error: query ? null : "address_postcode_required", checkedCode: stored ? stored.point.id : null }
}
