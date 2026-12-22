import type { PickerHost, PickerSelection, SearchOutcome } from "@zippendo/service-point-picker"
import type { InlineRate } from "@zippendo/service-point-picker/inline"
import { type RestCall, RestError } from "./rest"
import { errorBodySchema, servicePointsAnswerSchema } from "./schema"

/** The code `ServicePointSelection::select()` refuses a point with when a fresh search no longer lists it. */
const UNAVAILABLE_CODE = "zippendo_invalid_service_point"

/** The store refused the point as no longer offered: the picker says so and lists the points again. */
export class PointUnavailableError extends Error {
  readonly reason = "unavailable"
}

/**
 * Where one checkout stores the buyer's choice. A rejection carries the store's answer: a `RestError`, or the
 * Store API error body `extensionCartUpdate` rejects with.
 */
export interface SelectionStore {
  load(): PickerSelection | null
  save(rateId: string, pointId: string, signal: AbortSignal): Promise<unknown>
  clear(signal: AbortSignal): Promise<unknown>
}

export interface HostOptions {
  rest: RestCall
  timeoutMs: number
  /** The service point rate the picker shows under: a search lists that rate's points. */
  rate(): InlineRate | null
  store: SelectionStore
}

/** Runs `run` with a signal that aborts after `ms`, and rejects then even when `run` cannot be aborted. */
export const withDeadline = <T>(ms: number, run: (signal: AbortSignal) => Promise<T>): Promise<T> =>
  new Promise<T>((resolve, reject) => {
    const controller = new AbortController()
    const timer = window.setTimeout(() => {
      controller.abort()
      reject(new Error(`The store did not answer within ${ms} ms.`))
    }, ms)
    run(controller.signal)
      .then(resolve, reject)
      .finally(() => window.clearTimeout(timer))
  })

const refusal = (rejection: unknown): Error => {
  const answer = rejection instanceof RestError ? rejection.body : rejection
  const parsed = errorBodySchema.safeParse(answer)
  if (parsed.success && parsed.data.code === UNAVAILABLE_CODE) {
    return new PointUnavailableError("The store no longer offers this service point.")
  }
  return rejection instanceof Error ? rejection : new Error("The store did not store the service point.")
}

/**
 * The picker's host for both checkouts: points come from the store's `zippendo/v1/service-points` route, with the
 * merchant's map key and the rate's carrier pin when the store has them (the pin goes on the rate, so it shows without
 * a map too), the choice goes to the checkout's own `SelectionStore`, and every call to the store gives up after the
 * configured timeout (a timed-out search shows the picker's retryable error, a timed-out save its save error). After
 * the store refused a point as no longer offered, the next search skips the points the session quoted with the rates,
 * which may still list it.
 *
 * A timed-out save can still land: the block checkout's `extensionCartUpdate` cannot be aborted. The picker then shows
 * no point while the session holds the one the buyer tried to save, and an order placed without choosing again
 * carries that point. Accepted: it takes a store answer slower than `timeoutMs` (twice the API timeout plus a margin),
 * and the point is one the buyer picked and the store checked against a fresh search.
 */
export const createHost = (options: HostOptions): PickerHost => {
  let fresh = false
  const deadline = <T>(run: (signal: AbortSignal) => Promise<T>): Promise<T> => withDeadline(options.timeoutMs, run)

  return {
    loadSelection: async () => options.store.load(),
    saveSelection: async (selection) => {
      try {
        if (selection) await deadline((signal) => options.store.save(selection.rateId, selection.point.id, signal))
        else await deadline((signal) => options.store.clear(signal))
      } catch (rejection) {
        const error = refusal(rejection)
        if (error instanceof PointUnavailableError) fresh = true
        throw error
      }
    },
    search: async ({ countryCode, postalCode }): Promise<SearchOutcome> => {
      const rate = options.rate()
      if (!rate) return { kind: "none" }
      const query: Record<string, string> = { rate_id: rate.rateId, postcode: postalCode, country: countryCode }
      if (fresh) query.fresh = "1"
      const answer = await deadline((signal) => options.rest("service-points", { method: "GET", signal }, query))
      const parsed = servicePointsAnswerSchema.safeParse(answer)
      if (!parsed.success) return { kind: "error" }
      fresh = false
      const { servicePoints: points, map, pin } = parsed.data
      if (points.length === 0) return { kind: "none" }
      return {
        kind: "found",
        rates: [{ rateId: rate.rateId, label: rate.label, points, ...(pin ? { pin } : {}) }],
        map: map ? { googleMapsApiKey: map.googleMapsApiKey, pins: {} } : null
      }
    }
  }
}
