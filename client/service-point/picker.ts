import type { PickerHost } from "@zippendo/service-point-picker"
import type { ServicePointPickerGlobal } from "@zippendo/service-point-picker/global"
import type { PickerConfig } from "./schema"

export type CheckoutPicker = ReturnType<ServicePointPickerGlobal["mountInlinePicker"]>

/**
 * Says in the browser console why the picker is missing. A buyer then meets only the store's "choose a service point"
 * refusal; the usual cause is a script-optimising plugin that combined or delayed the store's scripts.
 */
export const warnMissing = (what: string): void => {
  console.warn(`Zippendo: the service point picker is off because ${what}.`)
}

/**
 * Mounts the picker from the vendored bundle (`assets/service-point-picker/`, this script's dependency: its code is
 * never bundled again here). The bundle's map script loads only once a search answer carries the merchant's map key.
 * Null when the bundle did not load, so the checkout goes on without it.
 */
export const mountPicker = (
  element: Element,
  config: PickerConfig,
  host: PickerHost,
  accentButtonSelector: string
): CheckoutPicker | null => {
  const bundle = window.ZippendoServicePointPicker
  if (!bundle) {
    warnMissing("its script (service-point-picker.js) did not load")
    return null
  }
  return bundle.mountInlinePicker(element, {
    host,
    translate: (key: string) => config.strings[key],
    locale: config.locale,
    mapScriptUrl: config.mapScriptUrl ?? null,
    accentButtonSelector
  })
}
