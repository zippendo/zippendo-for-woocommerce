import type { Destination, InlineRate } from "@zippendo/service-point-picker/inline"
import { z } from "zod/mini"

/** The container's `data-*`: the chosen rate and the shipping destination the store checks a point against. */
const containerSchema = z.object({
  rateId: z.string().check(z.minLength(1)),
  rateLabel: z.optional(z.string()),
  country: z.optional(z.string()),
  postcode: z.optional(z.string())
})

/** What the picker shows under: the chosen service point rate and the destination its points are searched near. */
export interface ClassicTarget {
  rate: InlineRate
  destination: Destination
}

/**
 * Reads `#zippendo-service-point`'s `dataset` (`ClassicCheckout::render_service_point_container()`); null when the
 * order review has no container or one the picker cannot read, which hides the picker.
 */
export const readContainer = (dataset: unknown): ClassicTarget | null => {
  const parsed = containerSchema.safeParse(dataset)
  if (!parsed.success) return null
  const { rateId, rateLabel = "", country = "", postcode = "" } = parsed.data
  return { rate: { rateId, label: rateLabel }, destination: { countryCode: country, postalCode: postcode } }
}
