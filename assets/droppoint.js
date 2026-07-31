/**
 * Zippendo pickup-point selector — CLASSIC checkout.
 *
 * Fills the `#zippendo-service-point` container (printed by ClassicCheckout on the chosen Zippendo
 * service-point rate) with a live <select> of nearby pickup points, and stores the chosen one back
 * to the REST controller. Plain vanilla JS; jQuery is used ONLY to listen for WooCommerce's
 * `updated_checkout` event (fired after the order-review fragment is re-rendered).
 *
 * Everything remote (point names/addresses) is written via `textContent`/DOM APIs — never innerHTML
 * — so a hostile point name can never inject markup. The server re-validates every selection, so
 * this file is a convenience layer, not a trust boundary.
 *
 * Localized via `wp_localize_script()` as `window.zippendoDroppoint`:
 *   { restUrl, nonce, selection: { rateId, point } | null, strings: {...} }
 */
;(function () {
  "use strict"

  var settings = window.zippendoDroppoint
  if (!settings || !settings.restUrl) {
    return
  }

  var $ = window.jQuery

  // rateId -> chosen point id (seeded from the restore-after-reload selection, updated on POST).
  var selectedByRate = {}
  if (settings.selection && settings.selection.rateId && settings.selection.point && settings.selection.point.id) {
    selectedByRate[settings.selection.rateId] = String(settings.selection.point.id)
  }

  // Cache the last fetched points so an unrelated `updated_checkout` re-renders instantly without
  // re-hitting the API. Keyed by rateId + postcode; a postcode change busts it (→ fresh fetch).
  var cache = { key: null, points: null }

  function apiUrl(path) {
    return settings.restUrl.replace(/\/$/, "") + path
  }

  function format(template, value) {
    return String(template).replace("%s", value)
  }

  function shipToDifferent() {
    var checkbox = document.getElementById("ship-to-different-address-checkbox")
    return !!(checkbox && checkbox.checked)
  }

  function fieldValue(id) {
    var el = document.getElementById(id)
    return el ? String(el.value || "").trim() : ""
  }

  function readPostcode() {
    if (shipToDifferent()) {
      var shipping = fieldValue("shipping_postcode")
      if (shipping) {
        return shipping
      }
    }
    return fieldValue("billing_postcode") || fieldValue("shipping_postcode")
  }

  function readCountry() {
    if (shipToDifferent()) {
      var shipping = fieldValue("shipping_country")
      if (shipping) {
        return shipping
      }
    }
    return fieldValue("billing_country") || fieldValue("shipping_country")
  }

  function request(method, path, body) {
    var options = {
      method: method,
      credentials: "same-origin",
      headers: { "X-WP-Nonce": settings.nonce }
    }
    if (body) {
      options.headers["Content-Type"] = "application/json"
      options.body = JSON.stringify(body)
    }

    return fetch(apiUrl(path), options).then(function (response) {
      return response.json().then(
        function (json) {
          return { ok: response.ok, body: json }
        },
        function () {
          return { ok: response.ok, body: null }
        }
      )
    })
  }

  /** Get (creating if needed) the mutable body element inside the container, cleared for re-render. */
  function freshBody(container) {
    var existing = container.querySelector(".zippendo-service-point__body")
    if (existing) {
      container.removeChild(existing)
    }
    var body = document.createElement("div")
    body.className = "zippendo-service-point__body"
    container.appendChild(body)
    return body
  }

  function setStatus(container, message, isError) {
    var body = freshBody(container)
    var status = document.createElement("p")
    status.className = "zippendo-service-point__status" + (isError ? " zippendo-service-point__status--error" : "")
    if (isError) {
      status.setAttribute("role", "alert")
    }
    status.textContent = message
    body.appendChild(status)
  }

  function showError(container) {
    setStatus(container, settings.strings.error, true)
  }

  function optionLabel(point) {
    var parts = [String(point.name || "")]
    if (point.address1) {
      parts.push(String(point.address1))
    }
    if (typeof point.distance === "number" && isFinite(point.distance)) {
      parts.push(format(settings.strings.distanceUnit, Math.round(point.distance)))
    }
    return parts.join(" — ")
  }

  function findPoint(points, id) {
    for (var i = 0; i < points.length; i++) {
      if (String(points[i].id) === String(id)) {
        return points[i]
      }
    }
    return null
  }

  function showConfirmation(body, point) {
    var confirm = body.querySelector(".zippendo-service-point__confirm")
    if (!confirm) {
      confirm = document.createElement("p")
      confirm.className = "zippendo-service-point__confirm"
      confirm.setAttribute("aria-live", "polite")
      body.appendChild(confirm)
    }
    if (!point) {
      confirm.textContent = ""
      return
    }
    var label = String(point.name || "")
    var suffix = []
    if (point.address1) {
      suffix.push(String(point.address1))
    }
    var cityLine = String(point.postalCode || "") + " " + String(point.city || "")
    cityLine = cityLine.trim()
    if (cityLine) {
      suffix.push(cityLine)
    }
    confirm.textContent = settings.strings.selected + " " + (suffix.length ? label + ", " + suffix.join(", ") : label)
  }

  function onSelect(container, rateId, points, select) {
    var id = select.value
    if (!id) {
      return
    }

    select.disabled = true
    request("POST", "/service-point", { rate_id: rateId, service_point_id: id })
      .then(function (result) {
        select.disabled = false
        if (!result.ok || !result.body || !result.body.servicePoint) {
          showError(container)
          return
        }
        var point = result.body.servicePoint
        selectedByRate[rateId] = String(point.id)
        var body = container.querySelector(".zippendo-service-point__body")
        if (body) {
          showConfirmation(body, point)
        }
      })
      .catch(function () {
        select.disabled = false
        showError(container)
      })
  }

  function renderSelect(container, rateId, points) {
    if (!points || !points.length) {
      setStatus(container, settings.strings.none)
      return
    }

    var body = freshBody(container)

    var select = document.createElement("select")
    select.className = "zippendo-service-point__select"

    var placeholder = document.createElement("option")
    placeholder.value = ""
    placeholder.textContent = settings.strings.placeholder
    select.appendChild(placeholder)

    points.forEach(function (point) {
      var option = document.createElement("option")
      option.value = String(point.id)
      option.textContent = optionLabel(point)
      select.appendChild(option)
    })

    var prior = selectedByRate[rateId]
    if (prior && findPoint(points, prior)) {
      select.value = prior
    }

    select.addEventListener("change", function () {
      onSelect(container, rateId, points, select)
    })

    body.appendChild(select)

    if (prior && findPoint(points, prior) && select.value === prior) {
      showConfirmation(body, findPoint(points, prior))
    }
  }

  function fetchAndRender(container, rateId, postcode) {
    setStatus(container, settings.strings.loading)

    var query =
      "/service-points?rate_id=" +
      encodeURIComponent(rateId) +
      "&postcode=" +
      encodeURIComponent(postcode) +
      "&country=" +
      encodeURIComponent(readCountry())

    request("GET", query)
      .then(function (result) {
        if (!result.ok) {
          showError(container)
          return
        }
        var points = (result.body && result.body.servicePoints) || []
        cache = { key: rateId + "|" + postcode, points: points }
        renderSelect(container, rateId, points)
      })
      .catch(function () {
        showError(container)
      })
  }

  function render() {
    var container = document.getElementById("zippendo-service-point")
    if (!container) {
      return
    }

    var rateId = container.getAttribute("data-rate-id") || ""
    if (!rateId) {
      return
    }

    var postcode = readPostcode()
    var key = rateId + "|" + postcode

    // Same rate + postcode as last time → re-render the (freshly re-created) container from cache
    // without another network round-trip.
    if (cache.key === key && cache.points) {
      renderSelect(container, rateId, cache.points)
      return
    }

    fetchAndRender(container, rateId, postcode)
  }

  if ($ && $.fn) {
    $(document.body).on("updated_checkout", render)
  }

  if ("loading" === document.readyState) {
    document.addEventListener("DOMContentLoaded", render)
  } else {
    render()
  }
})()
