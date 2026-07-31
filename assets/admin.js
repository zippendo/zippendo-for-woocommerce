/**
 * Zippendo checkout settings — admin behavior.
 *
 * Enqueued only on WooCommerce → Settings → Shipping → Zippendo (see
 * Settings::maybe_enqueue_admin_assets()). Wires the "Test connection" button to the
 * `zippendo/v1/connection-check` REST route. Plain vanilla JS, no build step — the checkout key
 * itself never reaches this file or the browser at all: the REST controller reads it server-side
 * and returns only a connection result.
 *
 * Localized via `wp_localize_script()` as `window.zippendoAdminSettings`:
 *   { restUrl: string, nonce: string, strings: { testing, success, error } }
 * (`success`/`error` contain a literal "%s" placeholder, replaced client-side.)
 */
;(function () {
  "use strict"

  function onReady(callback) {
    if ("loading" === document.readyState) {
      document.addEventListener("DOMContentLoaded", callback)
    } else {
      callback()
    }
  }

  function format(template, value) {
    return template.replace("%s", value)
  }

  onReady(function () {
    var button = document.getElementById("zippendo-test-connection")
    var result = document.getElementById("zippendo-test-connection-result")
    var settings = window.zippendoAdminSettings

    if (!button || !result || !settings) {
      return
    }

    button.addEventListener("click", function (event) {
      event.preventDefault()

      button.disabled = true
      result.className = "zippendo-test-connection-result"
      result.textContent = settings.strings.testing

      fetch(settings.restUrl, {
        method: "GET",
        credentials: "same-origin",
        headers: {
          "X-WP-Nonce": settings.nonce
        }
      })
        .then(function (response) {
          return response.json().then(function (body) {
            return { ok: response.ok, body: body }
          })
        })
        .then(function (parsed) {
          if (parsed.ok && parsed.body && true === parsed.body.ok) {
            result.className = "zippendo-test-connection-result zippendo-test-connection-result--success"
            result.textContent = format(settings.strings.success, parsed.body.orgName || "")
            return
          }

          var message = (parsed.body && (parsed.body.message || parsed.body.code)) || ""
          result.className = "zippendo-test-connection-result zippendo-test-connection-result--error"
          result.textContent = format(settings.strings.error, message)
        })
        .catch(function () {
          result.className = "zippendo-test-connection-result zippendo-test-connection-result--error"
          result.textContent = format(settings.strings.error, "")
        })
        .then(function () {
          button.disabled = false
        })
    })
  })
})()
