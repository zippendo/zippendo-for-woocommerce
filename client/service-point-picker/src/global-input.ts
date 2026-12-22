import { isFiniteNumber, isNonEmptyString, isRecord, isString } from "./guards"
import type { InlinePickerOptions, PickerHost, PickerSelection } from "./host"
import { parseSearchOutcome, parseSelection } from "./host-answers"
import { type Destination, type InlineRate, mountInlinePicker } from "./inline"
import { ENGLISH_STRINGS } from "./inline-strings"
import type { Translate } from "./strings"
import { parsePickerStyle } from "./style"

/** A host as plain JavaScript supplies it: three methods whose answers are unknown until parsed. */
interface ScriptHost {
  loadSelection(): unknown
  saveSelection(selection: PickerSelection | null): unknown
  search(query: { countryCode: string; postalCode: string }): unknown
}

const isScriptHost = (value: unknown): value is ScriptHost =>
  isRecord(value) &&
  typeof value.loadSelection === "function" &&
  typeof value.saveSelection === "function" &&
  typeof value.search === "function"

const nonEmptyOrNull = (value: unknown): string | null => (isNonEmptyString(value) ? value : null)

/**
 * A plain-JavaScript host may throw instead of rejecting, answer without a promise, or answer with any shape; the
 * picker chains on every call and trusts the `PickerHost` types, so each call becomes a promise (a throw its
 * rejection) and each answer is parsed (`host-answers.ts`). Called as methods, so a host object keeps its `this`.
 */
const promisedHost = (host: ScriptHost): PickerHost => {
  const call = (answer: () => unknown): Promise<unknown> => new Promise((resolve) => resolve(answer()))
  return {
    loadSelection: () => call(() => host.loadSelection()).then(parseSelection),
    saveSelection: (selection) => call(() => host.saveSelection(selection)).then(() => undefined),
    search: (query) => call(() => host.search(query)).then(parseSearchOutcome)
  }
}

const hostText = (translate: unknown, key: string): unknown => {
  if (typeof translate !== "function") return undefined
  try {
    return translate(key)
  } catch {
    return undefined
  }
}

/**
 * The host's texts, with English for any it leaves out, leaves empty or throws on, so a buyer never sees a key and a
 * broken catalog never stops the picker from drawing.
 */
export const withEnglish =
  (translate: unknown): Translate =>
  (key) => {
    const text = hostText(translate, key)
    return isNonEmptyString(text) ? text : ENGLISH_STRINGS[key]
  }

/**
 * What a TypeScript host passes (the WooCommerce checkouts): checked when it compiles, and parsed at run time all the
 * same, since the bundle's other caller is plain JavaScript (Magento).
 */
export interface ScriptPickerOptions extends Partial<Omit<InlinePickerOptions, "host" | "translate">> {
  host: PickerHost
  /** The host's text for a key; anything but a non-empty text falls back to English (`withEnglish`). */
  translate?: (key: string) => string | undefined
}

/** `InlinePickerOptions` from a plain-JavaScript caller; only a missing host is an error. */
export const parsePickerOptions = (value: unknown): InlinePickerOptions => {
  const options = isRecord(value) ? value : {}
  if (!isScriptHost(options.host)) {
    throw new TypeError("ZippendoServicePointPicker: options.host needs loadSelection, saveSelection and search")
  }
  return {
    host: promisedHost(options.host),
    translate: withEnglish(options.translate),
    locale: nonEmptyOrNull(options.locale),
    country: nonEmptyOrNull(options.country),
    style: parsePickerStyle(options.style),
    mapScriptUrl: nonEmptyOrNull(options.mapScriptUrl),
    accentButtonSelector: nonEmptyOrNull(options.accentButtonSelector) ?? undefined
  }
}

/** Anything without a rate id reads as "no service point rate". */
export const parseInlineRate = (value: unknown): InlineRate | null =>
  isRecord(value) && isNonEmptyString(value.rateId)
    ? { rateId: value.rateId, label: isString(value.label) ? value.label : "" }
    : null

/** A checkout field may hold a number (a postcode read from JSON) or nothing yet. */
const fieldText = (value: unknown): string => (isString(value) ? value : isFiniteNumber(value) ? String(value) : "")

export const parseDestination = (value: unknown): Destination => {
  const destination = isRecord(value) ? value : {}
  return { countryCode: fieldText(destination.countryCode), postalCode: fieldText(destination.postalCode) }
}

/** `InlinePicker` as plain JavaScript calls it: every argument is parsed before the picker sees it. */
export interface ScriptInlinePicker {
  setRate(rate: unknown): void
  setDestination(destination: unknown): void
  selectionUnavailable(): void
  destroy(): void
}

/**
 * `mountInlinePicker` for the browser bundle, whose callers are plain JavaScript (Magento's Knockout components,
 * WooCommerce's checkout scripts): everything they pass is parsed here, once.
 */
export const mountFromScript = (element: unknown, options: unknown): ScriptInlinePicker => {
  if (!(element instanceof Element)) {
    throw new TypeError("ZippendoServicePointPicker.mountInlinePicker: the first argument must be an element")
  }
  const picker = mountInlinePicker(element, parsePickerOptions(options))
  return {
    setRate: (rate) => picker.setRate(parseInlineRate(rate)),
    setDestination: (destination) => picker.setDestination(parseDestination(destination)),
    selectionUnavailable: () => picker.selectionUnavailable(),
    destroy: () => picker.destroy()
  }
}
