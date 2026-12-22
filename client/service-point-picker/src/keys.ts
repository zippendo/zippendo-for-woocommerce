const ARROW_KEYS: readonly string[] = ["ArrowUp", "ArrowDown", "ArrowLeft", "ArrowRight"]

const keyOf = (event: Event): unknown => ("key" in event ? event.key : undefined)

const isRepeat = (event: Event): boolean => "repeat" in event && event.repeat === true

const CAPTURE = { capture: true } as const

/**
 * Escape closes the window on keydown and focus goes back to the cards, so the key's keyup lands outside the window
 * and bubbles to the theme's cart drawer, which closes too (Dawn listens for keyup). Stops that keyup at `target`
 * (the document, capture phase). The next fresh key press ends the wait, so a window closed without a key (Android's
 * back gesture) never swallows a later Escape.
 */
export const swallowEscapeKeyup = (target: EventTarget): void => {
  const end = (): void => {
    target.removeEventListener("keyup", onKeyup, CAPTURE)
    target.removeEventListener("keydown", onKeydown, CAPTURE)
  }
  const onKeyup = (event: Event): void => {
    if (keyOf(event) !== "Escape") return
    event.stopPropagation()
    end()
  }
  const onKeydown = (event: Event): void => {
    if (!isRepeat(event)) end()
  }
  target.addEventListener("keyup", onKeyup, CAPTURE)
  target.addEventListener("keydown", onKeydown, CAPTURE)
}

/**
 * Whether the radio `click` or `change` being handled comes from an arrow key: browsers check the group's next radio
 * and fire both while the key is down. Another key, the key coming up or a pointer press clears it.
 */
export const arrowKeyTracker = (target: EventTarget): (() => boolean) => {
  let arrowDown = false
  target.addEventListener("keydown", (event) => {
    const key = keyOf(event)
    arrowDown = typeof key === "string" && ARROW_KEYS.includes(key)
  })
  target.addEventListener("keyup", () => {
    arrowDown = false
  })
  target.addEventListener("pointerdown", () => {
    arrowDown = false
  })
  return () => arrowDown
}
