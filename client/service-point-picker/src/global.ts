/**
 * The browser bundle's entry (`bun run build` → `dist/service-point-picker.js`, vendored by the WooCommerce plugin and
 * the Magento module): the inline mount on `window`, for checkout scripts that cannot import modules.
 */
import { mountFromScript, type ScriptPickerOptions } from "./global-input"
import type { InlinePicker } from "./inline"
import { PICKER_VERSION } from "./version"

export type { ScriptPickerOptions } from "./global-input"

export interface ServicePointPickerGlobal {
  /** `mountInlinePicker`, its arguments parsed first (`mountFromScript`). */
  mountInlinePicker(element: Element, options: ScriptPickerOptions): InlinePicker
  /** This package's version, for a host's logs. */
  version: string
}

declare global {
  interface Window {
    ZippendoServicePointPicker?: ServicePointPickerGlobal
  }
}

window.ZippendoServicePointPicker = { mountInlinePicker: mountFromScript, version: PICKER_VERSION }
