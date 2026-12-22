// `zod/mini` is Zod 4 tree-shaken to what these schemas use: each checkout script builds to 22 KB with it, 70 KB with `zod`.
import { z } from "zod/mini"

const nonEmpty = () => z.string().check(z.minLength(1))

/** A service point as the store sends it (`ServicePointSelection::normalize_point()`). */
export const servicePointSchema = z.object({
  id: nonEmpty(),
  name: nonEmpty(),
  address1: z.optional(z.string()),
  postalCode: z.optional(z.string()),
  city: z.optional(z.string()),
  countryCode: z.optional(z.string()),
  lat: z.optional(z.number()),
  lng: z.optional(z.number()),
  distance: z.optional(z.number()),
  openingHours: z.optional(z.array(z.string()))
})

/**
 * `GET /zippendo/v1/service-points`: the points, and the map key and carrier pin the store adds when Zippendo has them.
 * A map or pin the picker cannot read is none, so the list still shows.
 */
export const servicePointsAnswerSchema = z.object({
  servicePoints: z.array(servicePointSchema),
  map: z.catch(z.optional(z.nullable(z.object({ googleMapsApiKey: nonEmpty() }))), null),
  pin: z.catch(z.optional(z.nullable(nonEmpty())), null)
})

/** A WordPress REST or Store API error body; `code` says why. */
export const errorBodySchema = z.object({ code: z.string() })

/** The settings the store prints for either checkout (`PickerAssets::script_config()`). */
export const pickerConfigSchema = z.object({
  restUrl: nonEmpty(),
  nonce: z.string(),
  nonceUrl: nonEmpty(),
  locale: z.nullable(nonEmpty()),
  timeoutMs: z.int().check(z.positive()),
  strings: z.record(z.string(), z.string()),
  // Optional, so a checkout page cached before the map existed still mounts the picker.
  mapScriptUrl: z.optional(z.nullable(nonEmpty()))
})

export type PickerConfig = z.infer<typeof pickerConfigSchema>

export const destinationSchema = z.object({ countryCode: z.string(), postalCode: z.string() })

/** The point stored for a rate, as the store hands it to the picker's first render. */
export const storedSelectionSchema = z.object({ rateId: nonEmpty(), point: servicePointSchema })
