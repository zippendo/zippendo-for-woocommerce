import { type Child, FORMLESS, h, icon, KEY } from "./dom"
import {
  countryName,
  formatDistance,
  formatHours,
  interpolate,
  openingLines,
  rateHeading,
  visibleResults
} from "./format"
import type { PickerMap, PickerPoint, PickerRate } from "./host"
import { pinUrl } from "./map-points"
import { pointAddress } from "./point-text"
import type { PickerState } from "./state"
import { actionButton, type ViewContext } from "./ui"

/** The pickup panel in three parts, so the window can lay them out around its map column. */
export interface PanelParts {
  search: Child[]
  list: Child[]
  actions: Child[]
}

const hoursList = (point: PickerPoint, lines: readonly string[], context: ViewContext): Child =>
  point.hours
    ? h(
        "dl",
        { class: "zp-ps-hours__table" },
        formatHours(point.hours, context.locale).flatMap(({ days, times }) => [
          h("dt", {}, [days]),
          h("dd", {}, [times || context.translate("closed")])
        ])
      )
    : h(
        "ul",
        { class: "zp-ps-hours__lines" },
        lines.map((line) => h("li", {}, [line]))
      )

/** The carrier's pin next to each point (`pinUrl`), else a line pin. */
const pinGlyph = (rate: PickerRate, map: PickerMap | null): Child => {
  const pin = pinUrl(rate, map)
  return pin
    ? h("img", { class: "zp-ps-point__pin", src: pin, alt: "", width: "21", height: "26", loading: "lazy" })
    : icon("pin", "zp-ps-point__pin")
}

/** What the list and the actions read, so the inline mount draws them from its own state. */
export type ListState = Pick<PickerState, "results" | "checkedCode" | "error" | "saving">

const pointItems = (
  viewId: string,
  state: Pick<ListState, "checkedCode">,
  context: ViewContext,
  rate: PickerRate,
  rateIndex: number,
  map: PickerMap | null
): HTMLElement[] =>
  rate.points.map((point, index) => {
    const inputId = `${viewId}-point-${rateIndex}-${index}`
    const address = pointAddress(point, { postalCode: true })
    const lines = openingLines(point)
    const hasHours = Boolean(point.hours) || lines.length > 0
    const checked = point.id === state.checkedCode
    return h("li", { class: `zp-ps-point${checked ? " zp-ps-point--checked" : ""}` }, [
      h("input", {
        type: "radio",
        id: inputId,
        name: `${viewId}-point`,
        value: point.id,
        class: "zp-ps-point__radio",
        form: FORMLESS,
        checked,
        [KEY]: `point:${point.id}`
      }),
      h("label", { for: inputId, class: "zp-ps-point__label" }, [
        pinGlyph(rate, map),
        h("span", { class: "zp-ps-point__text" }, [
          h("span", { class: "zp-ps-name" }, [point.name]),
          address ? h("span", { class: "zp-ps-meta" }, [address]) : null
        ]),
        typeof point.distance === "number" &&
          h("span", { class: "zp-ps-chip" }, [formatDistance(point.distance, context.locale)])
      ]),
      hasHours &&
        h("details", { class: "zp-ps-hours" }, [
          h("summary", {}, [context.translate("opening_hours"), icon("chevron", "zp-ps-hours__icon")]),
          hoursList(point, lines, context)
        ])
    ])
  })

const searchPart = (viewId: string, state: PickerState, context: ViewContext): Child[] => {
  const t = context.translate
  const errorId = `${viewId}-error`
  const { error } = state
  return [
    h("p", { class: "zp-ps-intro" }, [t("intro")]),
    h("div", { class: "zp-ps-fields" }, [
      h("div", { class: "zp-ps-field" }, [
        h("label", { for: `${viewId}-country` }, [t("country")]),
        h("div", { class: "zp-ps-select" }, [
          h(
            "select",
            { id: `${viewId}-country`, class: "zp-ps-input", form: FORMLESS, [KEY]: "country" },
            context.countries.map((country) =>
              h("option", { value: country, selected: country === state.countryCode }, [
                countryName(country, context.locale)
              ])
            )
          ),
          icon("chevron", "zp-ps-select__icon")
        ])
      ]),
      h("div", { class: "zp-ps-field zp-ps-field--postcode" }, [
        h("label", { for: `${viewId}-postcode` }, [t("postcode")]),
        h("input", {
          id: `${viewId}-postcode`,
          type: "text",
          class: "zp-ps-input",
          form: FORMLESS,
          autocomplete: "postal-code",
          maxlength: context.postcodeMaxLength === null ? null : String(context.postcodeMaxLength),
          value: state.postalCode,
          [KEY]: "postcode",
          "aria-invalid": state.error === "postcode_required" ? "true" : null,
          "aria-describedby": state.error === "postcode_required" ? errorId : null
        })
      ]),
      actionButton(t(state.searching ? "searching" : "search"), "search", { busy: state.searching })
    ]),
    (error === "postcode_required" || error === "search_error") &&
      h("p", { class: "zp-ps-error", id: errorId }, [t(error)])
  ]
}

export const listPart = (viewId: string, state: ListState, context: ViewContext): Child[] => {
  if (!state.results) return []
  const { groups } = visibleResults(state.results.rates)
  if (groups.length === 0) {
    return [
      h("p", { class: "zp-ps-empty" }, [
        interpolate(context.translate("no_results"), { postcode: state.results.postalCode })
      ])
    ]
  }
  const { map } = state.results
  return groups.map((rate, rateIndex) =>
    h("fieldset", { class: "zp-ps-group" }, [
      h("legend", {}, [rateHeading(rate)]),
      h("ul", { class: "zp-ps-points", role: "list" }, pointItems(viewId, state, context, rate, rateIndex, map))
    ])
  )
}

export const actionsPart = (state: ListState, context: ViewContext): Child[] => {
  const t = context.translate
  const hasPoints = state.results !== null && visibleResults(state.results.rates).count > 0
  return [
    state.error === "save_error" && h("p", { class: "zp-ps-error" }, [t("save_error")]),
    hasPoints &&
      actionButton(t(state.saving ? "saving" : "choose"), "choose", {
        variant: "primary",
        busy: !state.checkedCode || state.saving
      }),
    context.mode === "inline" && actionButton(t("cancel"), "close", { variant: "link" })
  ]
}

export const panelParts = (viewId: string, state: PickerState, context: ViewContext): PanelParts => ({
  search: searchPart(viewId, state, context),
  list: listPart(viewId, state, context),
  actions: actionsPart(state, context)
})

/** Without `showModal`: the same panel under the cards, its list scrolling on its own. */
export const inlinePanel = (parts: PanelParts): HTMLElement =>
  h("div", { class: "zp-ps-inline" }, [
    ...parts.search,
    h("div", { class: "zp-ps-inline__list", [KEY]: "list" }, parts.list),
    h("div", { class: "zp-ps-actions" }, parts.actions)
  ])
