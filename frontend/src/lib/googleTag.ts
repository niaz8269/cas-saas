/**
 * Google tag (Google Analytics container GTM-TJHSZFDG), installed exactly as Google's "Install manually" snippet gives it.
 * Loaded once, only from the public website: the staff admin and the signed-in portals never load it, so no third-party
 * script runs next to students' personal records.
 */
const GOOGLE_TAG_ID = "GTM-TJHSZFDG"
const GOOGLE_TAG_SRC = `https://www.googletagmanager.com/gtm.js?id=${GOOGLE_TAG_ID}`

declare global {
  interface Window {
    dataLayer?: unknown[]
  }
}

export function loadGoogleTag(): void {
  if (typeof document === "undefined") return
  if (document.querySelector(`script[src="${GOOGLE_TAG_SRC}"]`)) return // already loaded

  window.dataLayer = window.dataLayer ?? []
  // Same as the snippet's gtag('js', new Date()): gtag() pushes its `arguments` object, not an array.
  const dataLayer = window.dataLayer
  function gtag(...args: unknown[]) {
    void args
    // eslint-disable-next-line prefer-rest-params
    dataLayer.push(arguments)
  }
  gtag("js", new Date())

  const script = document.createElement("script")
  script.async = true
  script.src = GOOGLE_TAG_SRC
  document.head.appendChild(script)
}
