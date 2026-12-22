/**
 * Every control points its `form` attribute at this id, which no element has: that gives it no form owner, so
 * inside a theme's `<form action="/cart">` Enter never submits the cart (the default button is often
 * "Check out") and the radios are not posted with it.
 */
export const FORMLESS = "zp-ps-formless"
/** A control's identity across re-renders, so focus can return to it. */
export const KEY = "data-zp-ps-key"
export const ACTION = "data-zp-ps-action"
export const METHOD = "data-zp-ps-method"

export type Attributes = Readonly<Record<string, string | boolean | null | undefined>>
export type Child = Node | string | null | false

export const h = (tag: string, attributes: Attributes = {}, children: readonly Child[] = []): HTMLElement => {
  const element = document.createElement(tag)
  for (const [name, value] of Object.entries(attributes)) {
    if (value === true) element.setAttribute(name, "")
    else if (typeof value === "string") element.setAttribute(name, value)
  }
  for (const child of children) if (child !== null && child !== false) element.append(child)
  return element
}

export const replaceChildren = (parent: Element, children: readonly Child[]): void => {
  parent.textContent = ""
  for (const child of children) if (child !== null && child !== false) parent.append(child)
}

const SVG_NS = "http://www.w3.org/2000/svg"

const ICONS = {
  home: ["M3.5 10.5 12 3.5l8.5 7", "M5.5 9v10.5h13V9", "M10 19.5v-5.5h4v5.5"],
  pin: [
    "M12 21s-6.5-5.8-6.5-11a6.5 6.5 0 0 1 13 0c0 5.2-6.5 11-6.5 11z",
    "M12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z"
  ],
  close: ["M6 6l12 12", "M18 6 6 18"],
  chevron: ["m6 9 6 6 6-6"]
} as const

export type IconName = keyof typeof ICONS

const ICON_ATTRIBUTES: Readonly<Record<string, string>> = {
  viewBox: "0 0 24 24",
  fill: "none",
  stroke: "currentColor",
  "stroke-width": "1.75",
  "stroke-linecap": "round",
  "stroke-linejoin": "round",
  "aria-hidden": "true",
  focusable: "false"
}

/** A decorative line icon in the text colour. */
export const icon = (name: IconName, className: string): SVGSVGElement => {
  const svg = document.createElementNS(SVG_NS, "svg")
  svg.setAttribute("class", className)
  for (const [attribute, value] of Object.entries(ICON_ATTRIBUTES)) svg.setAttribute(attribute, value)
  for (const d of ICONS[name]) {
    const path = document.createElementNS(SVG_NS, "path")
    path.setAttribute("d", d)
    svg.append(path)
  }
  return svg
}

export const findByKey = (scope: Element, key: string): HTMLElement | null => {
  for (const element of Array.from(scope.querySelectorAll(`[${KEY}]`))) {
    if (element.getAttribute(KEY) === key && element instanceof HTMLElement) return element
  }
  return null
}
