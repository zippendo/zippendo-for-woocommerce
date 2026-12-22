/**
 * The service point picker in the block checkout: a FORCED inner block of `woocommerce/checkout-shipping-methods-block`
 * (`registerCheckoutBlock({ metadata, component, force: true })`; verified in WooCommerce 10.9's
 * `wc-cart-checkout-base` bundle: a forced block renders on the frontend although the saved checkout template does not
 * hold it). It mounts the shared picker once a service point rate is first chosen, so the stored point it starts with
 * is the one for that rate, and from then on hands it the rate and destination of every cart the Store API answers
 * with. Points come from the shared host's REST search; the choice is stored and forgotten through
 * `extensionCartUpdate` (the `zippendo` update callback, `StoreApi::handle_update()`), whose answer refreshes the cart.
 */
import { extensionCartUpdate, registerCheckoutBlock } from "@woocommerce/blocks-checkout"
import { getSetting } from "@woocommerce/settings"
import type { PickerSelection } from "@zippendo/service-point-picker"
import type { InlineRate } from "@zippendo/service-point-picker/inline"
import { useSelect } from "@wordpress/data"
import { useEffect, useMemo, useRef } from "@wordpress/element"
import { createHost } from "../../service-point/host"
import { type CheckoutPicker, mountPicker, warnMissing } from "../../service-point/picker"
import { createRestClient } from "../../service-point/rest"
import { type PickerConfig, pickerConfigSchema } from "../../service-point/schema"
import metadata from "./block.json"
import { readCheckout } from "./checkout"

const NAMESPACE = "zippendo"
const CART_STORE = "wc/store/cart"

const settings = pickerConfigSchema.safeParse(getSetting("zippendo_data", null))
if (!settings.success) warnMissing("its settings (zippendo_data) are missing or unreadable")

interface MountedPicker {
  picker: CheckoutPicker
  /** The rate the host searches points for, kept in step with the picker's. */
  current: { rate: InlineRate | null }
}

const mountBlocksPicker = (
  element: Element,
  config: PickerConfig,
  selection: PickerSelection | null
): MountedPicker | null => {
  const current: MountedPicker["current"] = { rate: null }
  const host = createHost({
    rest: createRestClient(config),
    timeoutMs: config.timeoutMs,
    rate: () => current.rate,
    store: {
      load: () => selection,
      save: (_rateId, pointId) =>
        extensionCartUpdate({
          namespace: NAMESPACE,
          data: { action: "select-service-point", servicePointId: pointId }
        }),
      clear: () => extensionCartUpdate({ namespace: NAMESPACE, data: { action: "clear-service-point" } })
    }
  })
  const picker = mountPicker(element, config, host, ".wc-block-components-checkout-place-order-button")
  return picker ? { picker, current } : null
}

const ServicePointBlock = () => {
  const cart: unknown = useSelect((select) => select(CART_STORE).getCartData?.(), [])
  const checkout = useMemo(() => readCheckout(cart), [cart])
  const slot = useRef<HTMLDivElement | null>(null)
  const mounted = useRef<MountedPicker | null>(null)
  const selection = useRef<PickerSelection | null>(null)
  selection.current = checkout?.selection ?? null

  const rateId = checkout?.rate?.rateId ?? null
  const rateLabel = checkout?.rate?.label ?? ""
  const countryCode = checkout?.destination.countryCode ?? ""
  const postalCode = checkout?.destination.postalCode ?? ""

  useEffect(() => {
    if (!mounted.current && rateId && slot.current && settings.success) {
      mounted.current = mountBlocksPicker(slot.current, settings.data, selection.current)
    }
    if (!mounted.current) return
    const { picker, current } = mounted.current
    picker.setDestination({ countryCode, postalCode })
    current.rate = rateId ? { rateId, label: rateLabel } : null
    picker.setRate(current.rate)
  }, [rateId, rateLabel, countryCode, postalCode])

  useEffect(
    () => () => {
      mounted.current?.picker.destroy()
      mounted.current = null
    },
    []
  )

  return <div ref={slot} className='zippendo-service-point' />
}

registerCheckoutBlock({
  metadata,
  component: ServicePointBlock,
  force: true
})
