interface PointText {
  name: string
  address1?: string | null
  postalCode?: string | null
  city?: string | null
}

/** "Vesterbrogade 101, København V"; with `postalCode` (the chosen point's card): "Vesterbrogade 101, 1620 København V". */
export const pointAddress = (point: Omit<PointText, "name">, { postalCode = false } = {}): string =>
  [point.address1, [postalCode ? point.postalCode : null, point.city].filter(Boolean).join(" ")]
    .filter(Boolean)
    .join(", ")

/** The text stored with a choice (Shopify's `_zippendo_service_point_label`) and shown when the point is not loaded. */
export const pointLabel = (point: Pick<PointText, "name" | "address1">): string =>
  [point.name, point.address1].filter(Boolean).join(", ")

/** "400 m" / "1,2 km", in the cart picker and the checkout picker alike. */
export const formatDistance = (meters: number | null | undefined, locale: string): string => {
  if (meters == null || !Number.isFinite(meters)) return ""
  const rounded = Math.round(meters)
  if (rounded < 1000) return `${rounded} m`
  return `${new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(rounded / 1000)} km`
}
