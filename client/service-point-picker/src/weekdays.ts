/**
 * Shopify's `Weekday` enum, Monday first. Shared by the service point picker, the native pickup point map, the
 * checkout picker's hours and the API; dependency-free because the storefront and checkout bundles include it.
 */
export const WEEKDAYS = ["MONDAY", "TUESDAY", "WEDNESDAY", "THURSDAY", "FRIDAY", "SATURDAY", "SUNDAY"] as const
export type Weekday = (typeof WEEKDAYS)[number]
