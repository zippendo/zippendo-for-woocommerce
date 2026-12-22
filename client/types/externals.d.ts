/**
 * Ambient type declarations for the WordPress / WooCommerce runtime globals the checkout scripts import.
 *
 * At build time `@wordpress/scripts` externalizes every one of these imports to a runtime global
 * (`window.wp.*` / `window.wc.*` / `window.jQuery`) and records the script-handle dependency in the emitted
 * `*.asset.php` — the packages are never bundled. They are also not installed as resolvable
 * dependencies of this app, so these declarations give TypeScript accurate contracts (verified
 * against WooCommerce 10.9's vendored blocks source) without pulling the heavy packages in.
 */

declare module '@wordpress/element' {
  export function useEffect(effect: () => void | (() => void), deps?: readonly unknown[]): void
  export function useMemo<T>(factory: () => T, deps: readonly unknown[]): T
  export function useRef<T>(initial: T): { current: T }
}

declare module '@wordpress/data' {
  /** A store descriptor or its string key (e.g. `'wc/store/cart'`). */
  type StoreRef = string | { name: string }
  interface Selectors {
    getCartData?: () => unknown
    [selector: string]: unknown
  }
  export function useSelect<T>(mapSelect: (select: (store: StoreRef) => Selectors) => T, deps?: readonly unknown[]): T
}

declare module '@wordpress/html-entities' {
  /** The text an HTML fragment's entities stand for (`&#8211;` → `–`). */
  export function decodeEntities(html: string): string
}

declare module '@woocommerce/blocks-checkout' {
  interface CheckoutBlockRegistration {
    metadata: { name: string; parent?: string | string[]; [key: string]: unknown }
    component: (props?: Record<string, unknown>) => unknown
    force?: boolean
  }
  export function registerCheckoutBlock(registration: CheckoutBlockRegistration): void
  /** Resolves with the updated cart; rejects with the Store API error body (`{ code, message, data }`). */
  export function extensionCartUpdate(args: { namespace: string; data: Record<string, unknown> }): Promise<unknown>
}

declare module '@woocommerce/settings' {
  /** A value the store added to `wcSettings` (an integration's script data is `<name>_data`). */
  export function getSetting(name: string, fallback?: unknown): unknown
}

declare module 'jquery' {
  interface JQueryLike {
    on(events: string, handler: () => void): JQueryLike
  }
  /** `jQuery(element)`, or `jQuery(callback)` to run on DOM ready. */
  const jQuery: (target: Element | (() => void)) => JQueryLike
  export default jQuery
}

declare module 'react/jsx-runtime' {
  export const jsx: unknown
  export const jsxs: unknown
  export const Fragment: unknown
}

// Minimal, permissive JSX contract for the automatic runtime (no react types installed).
declare namespace JSX {
  type Element = unknown
  interface ElementChildrenAttribute {
    children: unknown
  }
  interface IntrinsicElements {
    [elemName: string]: Record<string, unknown>
  }
}
