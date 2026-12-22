/**
 * The map pin's size on screen in CSS pixels, in the cart map and the checkout picker's; the API draws it at
 * `CHECKOUT_MARKER_SCALE` (packages/shopify `checkout-picker/contract.ts`) times this.
 */
export const CHECKOUT_MARKER_PX = { width: 42, height: 51 } as const
