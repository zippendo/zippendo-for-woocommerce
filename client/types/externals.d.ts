/**
 * Ambient type declarations for the WordPress / WooCommerce runtime globals this block imports.
 *
 * At build time `@wordpress/scripts` externalizes every one of these imports to a runtime global
 * (`window.wp.*` / `window.wc.*`) and records the script-handle dependency in the emitted
 * `*.asset.php` — the packages are never bundled. They are also not installed as resolvable
 * dependencies of this app, so these declarations give TypeScript accurate contracts (verified
 * against WooCommerce 10.9's vendored blocks source) without pulling the heavy packages in.
 */

declare module '*.scss'
declare module '*.css'

declare module '@wordpress/i18n' {
  export function __(text: string, domain?: string): string
  export function sprintf(format: string, ...args: (string | number)[]): string
}

declare module '@wordpress/element' {
  export function useState<T>(initial: T | (() => T)): [T, (value: T | ((prev: T) => T)) => void]
  export function useEffect(effect: () => void | (() => void), deps?: readonly unknown[]): void
  export function useCallback<T extends (...args: never[]) => unknown>(callback: T, deps: readonly unknown[]): T
  export function useMemo<T>(factory: () => T, deps: readonly unknown[]): T
}

declare module '@wordpress/data' {
  /** A store descriptor or its string key (e.g. `'wc/store/cart'`). */
  type StoreRef = string | { name: string }
  interface Selectors {
    getCartData?: () => { extensions?: Record<string, unknown> } | undefined
    [selector: string]: unknown
  }
  export function useSelect<T>(mapSelect: (select: (store: StoreRef) => Selectors) => T, deps?: readonly unknown[]): T
}

declare module '@woocommerce/blocks-checkout' {
  interface CheckoutBlockRegistration {
    metadata: { name: string; parent?: string | string[]; [key: string]: unknown }
    component: (props?: Record<string, unknown>) => unknown
    force?: boolean
  }
  export function registerCheckoutBlock(registration: CheckoutBlockRegistration): void
  export function extensionCartUpdate(args: { namespace: string; data: Record<string, unknown> }): Promise<unknown>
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
