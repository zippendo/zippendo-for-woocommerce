/**
 * Type guards for the hand-written parsers that run where zod must not be bundled (this picker, and Shopify's
 * extensions, functions and theme).
 */

export const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === "object" && value !== null && !Array.isArray(value)

export const isString = (value: unknown): value is string => typeof value === "string"

export const isNonEmptyString = (value: unknown): value is string => typeof value === "string" && value.length > 0

export const isNullableString = (value: unknown): value is string | null => value === null || typeof value === "string"

export const isFiniteNumber = (value: unknown): value is number => typeof value === "number" && Number.isFinite(value)
