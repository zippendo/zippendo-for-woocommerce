import { isRecord, isString } from "./guards"
import { WEEKDAYS, type Weekday } from "./weekdays"

/**
 * Opening hours grouped into runs of identical days; an empty `periods` means closed. Written by hand because this
 * package must not bundle zod: it is `weeklyHoursSchema`'s type in packages/shopify, whose `wire.test.ts` pins the two.
 */
export type WeeklyHours = Array<{
  fromDay: Weekday
  toDay: Weekday
  periods: Array<{ opens: string; closes: string }>
}>

const isWeekday = (v: unknown): v is Weekday => WEEKDAYS.some((day) => day === v)

const parsePeriods = (v: unknown): WeeklyHours[number]["periods"] | null => {
  if (!Array.isArray(v)) return null
  const periods: WeeklyHours[number]["periods"] = []
  for (const p of v) {
    if (!isRecord(p) || !isString(p.opens) || !isString(p.closes)) return null
    periods.push({ opens: p.opens, closes: p.closes })
  }
  return periods
}

/**
 * The groups as written, or null when any of them cannot be read. An empty list stays empty: a caller that shows the
 * carrier's own lines when there are no groups reads it as none (`host-answers.ts`).
 */
export const parseWeeklyHours = (v: unknown): WeeklyHours | null => {
  if (!Array.isArray(v)) return null
  const hours: WeeklyHours = []
  for (const g of v) {
    if (!isRecord(g) || !isWeekday(g.fromDay) || !isWeekday(g.toDay)) return null
    const periods = parsePeriods(g.periods)
    if (!periods) return null
    hours.push({ fromDay: g.fromDay, toDay: g.toDay, periods })
  }
  return hours
}

// 2026-06-22 is a Monday: offsets give each weekday's short name without a hand-made table.
const dayName = (day: Weekday, locale: string): string =>
  new Intl.DateTimeFormat(locale, { weekday: "short", timeZone: "UTC" }).format(
    new Date(Date.UTC(2026, 5, 22 + WEEKDAYS.indexOf(day)))
  )

/** An empty `times` means closed; the caller shows its localized "Closed" text. */
export const formatWeeklyHours = (hours: WeeklyHours, locale: string): Array<{ days: string; times: string }> =>
  hours.map(({ fromDay, toDay, periods }) => ({
    days: fromDay === toDay ? dayName(fromDay, locale) : `${dayName(fromDay, locale)}–${dayName(toDay, locale)}`,
    times: periods.map((p) => `${p.opens}–${p.closes}`).join(", ")
  }))
