/**
 * The service point picker in the classic checkout (`[woocommerce_checkout]`). The store prints an empty
 * `#zippendo-service-point` under the chosen service point rate (`ClassicCheckout::render_service_point_container()`)
 * and replaces it with every order review refresh, so one picker lives in a slot that moves into the new container
 * after each refresh; without the container the picker hides. Points come from the shared host's REST search; the
 * choice is stored with `POST /zippendo/v1/service-point` and forgotten with `DELETE`.
 */
import type { InlineRate } from "@zippendo/service-point-picker/inline"
import jQuery from "jquery"
import { z } from "zod/mini"
import { createHost } from "../service-point/host"
import { mountPicker, warnMissing } from "../service-point/picker"
import { createRestClient } from "../service-point/rest"
import { pickerConfigSchema, storedSelectionSchema } from "../service-point/schema"
import { readContainer } from "./container"

declare global {
  interface Window {
    /** Printed by `ClassicCheckout::maybe_enqueue_assets()`. */
    zippendoClassicCheckout?: unknown
  }
}

const CONTAINER_ID = "zippendo-service-point"

const classicConfigSchema = z.extend(pickerConfigSchema, {
  // A stored point the picker cannot read starts it without one rather than not at all.
  selection: z.catch(z.nullable(storedSelectionSchema), null)
})

const start = (): void => {
  const parsed = classicConfigSchema.safeParse(window.zippendoClassicCheckout)
  if (!parsed.success) {
    warnMissing("its settings (zippendoClassicCheckout) are missing or unreadable")
    return
  }
  const config = parsed.data
  const rest = createRestClient(config)

  let rate: InlineRate | null = null
  const host = createHost({
    rest,
    timeoutMs: config.timeoutMs,
    rate: () => rate,
    store: {
      load: () => config.selection,
      save: (rateId, pointId, signal) =>
        rest("service-point", { method: "POST", signal, body: { rate_id: rateId, service_point_id: pointId } }),
      clear: (signal) => rest("service-point", { method: "DELETE", signal })
    }
  })

  const slot = document.createElement("div")
  const picker = mountPicker(slot, config, host, "#place_order")
  if (!picker) return

  const sync = (): void => {
    const container = document.getElementById(CONTAINER_ID)
    const target = container ? readContainer({ ...container.dataset }) : null
    if (!container || !target) {
      rate = null
      picker.setRate(null)
      return
    }
    if (slot.parentNode !== container) container.append(slot)
    picker.setDestination(target.destination)
    rate = target.rate
    picker.setRate(rate)
  }

  sync()
  jQuery(document.body).on("updated_checkout", sync)
}

jQuery(start)
