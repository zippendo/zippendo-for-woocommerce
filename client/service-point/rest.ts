import { z } from "zod/mini"
import { errorBodySchema } from "./schema"

/** A non-2xx answer from the store's REST API, with its body for the caller to read. */
export class RestError extends Error {
  readonly status: number
  readonly body: unknown

  constructor(status: number, body: unknown) {
    super(`The store answered HTTP ${status}.`)
    this.status = status
    this.body = body
  }
}

export interface RestRequest {
  method: "GET" | "POST" | "DELETE"
  nonce: string
  signal: AbortSignal
  body?: Record<string, string>
}

/** `{restUrl}/{path}` with a query; `restUrl` may itself carry `?rest_route=` on a site without pretty links. */
export const restUrl = (base: string, path: string, query: Record<string, string> = {}): URL => {
  const url = new URL(`${base.replace(/\/+$/, "")}/${path}`, window.location.href)
  for (const [name, value] of Object.entries(query)) url.searchParams.set(name, value)
  return url
}

/** One call to the `zippendo/v1` routes; resolves with the parsed JSON body, rejects with a `RestError` on non-2xx. */
export const rest = async (url: URL, request: RestRequest): Promise<unknown> => {
  const response = await fetch(url, {
    method: request.method,
    credentials: "same-origin",
    signal: request.signal,
    headers: {
      Accept: "application/json",
      "X-WP-Nonce": request.nonce,
      ...(request.body ? { "Content-Type": "application/json" } : {})
    },
    body: request.body ? JSON.stringify(request.body) : undefined
  })
  const body: unknown = await response.json().catch(() => null)
  if (!response.ok) throw new RestError(response.status, body)
  return body
}

/** WordPress's answer to a `wp_rest` nonce that has expired (`rest_cookie_check_errors()`). */
const EXPIRED_NONCE_CODE = "rest_cookie_invalid_nonce"

const freshNonceSchema = z.object({ nonce: z.string().check(z.minLength(1)) })

const isExpiredNonce = (rejection: unknown): boolean =>
  rejection instanceof RestError &&
  rejection.status === 403 &&
  errorBodySchema.safeParse(rejection.body).data?.code === EXPIRED_NONCE_CODE

export interface RestClientOptions {
  restUrl: string
  nonce: string
  /** `PickerAssets::NONCE_ACTION`: answers with a fresh nonce. */
  nonceUrl: string
}

export type RestCall = (
  path: string,
  request: Omit<RestRequest, "nonce">,
  query?: Record<string, string>
) => Promise<unknown>

/**
 * Calls to the `zippendo/v1` routes with the nonce the page was printed with. A checkout left open past the nonce's
 * life (12 to 24 hours) would otherwise be refused every call; on that refusal the client fetches a fresh nonce,
 * keeps it for later calls and tries the call once more.
 */
export const createRestClient = (options: RestClientOptions): RestCall => {
  let nonce = options.nonce
  const renew = async (signal: AbortSignal): Promise<void> => {
    const response = await fetch(options.nonceUrl, { credentials: "same-origin", signal })
    nonce = freshNonceSchema.parse(await response.json()).nonce
  }
  return async (path, request, query) => {
    const url = restUrl(options.restUrl, path, query)
    try {
      return await rest(url, { ...request, nonce })
    } catch (rejection) {
      if (!isExpiredNonce(rejection)) throw rejection
      await renew(request.signal)
      return rest(url, { ...request, nonce })
    }
  }
}
