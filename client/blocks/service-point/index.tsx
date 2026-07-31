/**
 * Zippendo pickup-point selector — WooCommerce Blocks (Store API) checkout inner block.
 *
 * Registered as a FORCED inner block of `woocommerce/checkout-shipping-methods-block` via
 * `registerCheckoutBlock({ metadata, component, force: true })` (verified in WooCommerce 10.9's
 * `wc-cart-checkout-base` bundle: a registered block renders on the frontend when `force === true`
 * even though it is not present in the saved checkout template markup). It reads the live
 * `zippendo` extension data the Store API attaches to the cart (`cartData.extensions.zippendo`),
 * renders nothing unless a Zippendo service-point rate is chosen, and otherwise shows a native
 * `<select>` of the nearby pickup points. Choosing one posts the selection through
 * `extensionCartUpdate` to the `zippendo` cart/extensions update callback, which validates it
 * server-side (fresh fetch) and stores it — the same path the order gate then trusts.
 */
import { registerCheckoutBlock, extensionCartUpdate } from "@woocommerce/blocks-checkout"
import { useCallback, useEffect, useState } from "@wordpress/element"
import { useSelect } from "@wordpress/data"
import { __, sprintf } from "@wordpress/i18n"
import metadata from "./block.json"
import "./style.scss"

const NAMESPACE = "zippendo"
const SELECT_ACTION = "select-service-point"
const CART_STORE = "wc/store/cart"

interface ServicePoint {
  id: string
  name: string
  address1?: string
  postalCode?: string
  city?: string
  distance?: number
}

interface ZippendoCartExtension {
  selectedRateIsServicePoint: boolean
  rateId: string | null
  servicePoints: ServicePoint[]
  selectedServicePoint: ServicePoint | null
}

const EMPTY: ZippendoCartExtension = {
  selectedRateIsServicePoint: false,
  rateId: null,
  servicePoints: [],
  selectedServicePoint: null
}

/** A one-line label for a pickup point: name — address, postcode city — distance. */
const optionLabel = (point: ServicePoint): string => {
  const address = [point.address1, [point.postalCode, point.city].filter(Boolean).join(" ")].filter(Boolean).join(", ")
  const parts = [point.name]
  if (address) {
    parts.push(address)
  }
  if (typeof point.distance === "number" && Number.isFinite(point.distance)) {
    // translators: %s is the distance in meters.
    parts.push(sprintf(__("%s m", "zippendo-for-woocommerce"), Math.round(point.distance)))
  }
  return parts.join(" — ")
}

/** Narrow the raw cart extension value to the typed shape, falling back to the empty state. */
const readExtension = (value: unknown): ZippendoCartExtension => {
  if (typeof value !== "object" || value === null) {
    return EMPTY
  }
  const data = value as Partial<ZippendoCartExtension>
  return {
    selectedRateIsServicePoint: data.selectedRateIsServicePoint === true,
    rateId: typeof data.rateId === "string" ? data.rateId : null,
    servicePoints: Array.isArray(data.servicePoints) ? data.servicePoints : [],
    selectedServicePoint:
      data.selectedServicePoint && typeof data.selectedServicePoint === "object" ? data.selectedServicePoint : null
  }
}

const errorMessage = (err: unknown): string => {
  if (err && typeof err === "object" && "message" in err) {
    const message = (err as { message?: unknown }).message
    if (typeof message === "string" && message !== "") {
      return message
    }
  }
  return __("Could not select that pickup point. Please try again.", "zippendo-for-woocommerce")
}

const ServicePointBlock = () => {
  const data = useSelect((select) => {
    const cart = select(CART_STORE).getCartData?.()
    return readExtension(cart?.extensions?.[NAMESPACE])
  }, [])

  const [value, setValue] = useState("")
  const [pending, setPending] = useState(false)
  const [error, setError] = useState("")

  const selectedId = data.selectedServicePoint?.id ?? ""
  useEffect(() => {
    setValue(selectedId)
  }, [selectedId])

  const onChange = useCallback(async (event: { target: { value: string } }) => {
    const servicePointId = event.target.value
    setValue(servicePointId)
    setError("")
    if (servicePointId === "") {
      return
    }
    setPending(true)
    try {
      await extensionCartUpdate({
        namespace: NAMESPACE,
        data: { action: SELECT_ACTION, servicePointId }
      })
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setPending(false)
    }
  }, [])

  if (!data.selectedRateIsServicePoint) {
    return null
  }

  return (
    <div className='zippendo-service-point-block' data-testid='zippendo-service-point-block'>
      <label className='zippendo-service-point-block__label' htmlFor='zippendo-service-point-select'>
        {__("Choose a pickup point", "zippendo-for-woocommerce")}
      </label>
      <select
        id='zippendo-service-point-select'
        className='zippendo-service-point-block__select'
        value={value}
        onChange={onChange}
        disabled={pending}
      >
        <option value=''>{__("Select a pickup point…", "zippendo-for-woocommerce")}</option>
        {data.servicePoints.map((point) => (
          <option key={point.id} value={point.id}>
            {optionLabel(point)}
          </option>
        ))}
      </select>
      {data.servicePoints.length === 0 && (
        <p className='zippendo-service-point-block__empty'>
          {__("No pickup points found near this address.", "zippendo-for-woocommerce")}
        </p>
      )}
      {error !== "" && (
        <p className='zippendo-service-point-block__error' role='alert'>
          {error}
        </p>
      )}
    </div>
  )
}

registerCheckoutBlock({
  metadata,
  component: ServicePointBlock,
  force: true
})
