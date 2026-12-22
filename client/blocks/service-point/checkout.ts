import { decodeEntities } from "@wordpress/html-entities"
import type { PickerSelection } from "@zippendo/service-point-picker"
import type { Destination, InlineRate } from "@zippendo/service-point-picker/inline"
import { z } from "zod/mini"
import { destinationSchema, servicePointSchema } from "../../service-point/schema"

/** A WooCommerce rate id is `zippendo:{instance}:{bare rate id}`; the extension names the bare one. */
const ZIPPENDO_RATE_ID = /^zippendo:\d+:(.+)$/

/** `cartData.extensions.zippendo` (`StoreApi::cart_extension_data()`). */
const extensionSchema = z.object({
  rateId: z.nullable(z.string().check(z.minLength(1))),
  // A stored point the picker cannot read starts it without one rather than not at all.
  selectedServicePoint: z.catch(z.nullable(servicePointSchema), null),
  destination: destinationSchema
})

const shippingPackagesSchema = z.array(
  z.object({
    shipping_rates: z.array(z.object({ rate_id: z.string(), name: z.string(), selected: z.boolean() }))
  })
)

const cartSchema = z.object({
  extensions: z.object({ zippendo: extensionSchema }),
  shippingRates: z.catch(shippingPackagesSchema, [])
})

/** What the picker needs from the block checkout's cart. */
export interface BlocksCheckout {
  rate: InlineRate | null
  destination: Destination
  selection: PickerSelection | null
}

/**
 * The Store API sends a rate's name as HTML (`wptexturize()` turns `PostNord - Pakkeshop` into `PostNord &#8211;
 * Pakkeshop`); the picker writes it as text, so it is decoded first, as WooCommerce's own rate list does.
 */
const selectedRateName = (packages: z.infer<typeof shippingPackagesSchema>, bareRateId: string): string => {
  for (const { shipping_rates: rates } of packages) {
    for (const rate of rates) {
      if (rate.selected && (ZIPPENDO_RATE_ID.exec(rate.rate_id)?.[1] ?? rate.rate_id) === bareRateId) {
        return decodeEntities(rate.name)
      }
    }
  }
  return ""
}

/**
 * The chosen service point rate, the stored point and the destination from the cart the Store API answered with;
 * null when the cart carries no readable `zippendo` extension. The destination is the store's, not the address form's,
 * which changes with every key press.
 */
export const readCheckout = (cart: unknown): BlocksCheckout | null => {
  const parsed = cartSchema.safeParse(cart)
  if (!parsed.success) return null
  const { rateId, selectedServicePoint, destination } = parsed.data.extensions.zippendo
  if (!rateId) return { rate: null, destination, selection: null }
  return {
    rate: { rateId, label: selectedRateName(parsed.data.shippingRates, rateId) },
    destination,
    selection: selectedServicePoint ? { rateId, point: selectedServicePoint } : null
  }
}
