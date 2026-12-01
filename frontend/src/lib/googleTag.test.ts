import { loadGoogleTag } from "./googleTag"

const SRC = "https://www.googletagmanager.com/gtm.js?id=GTM-TJHSZFDG"

afterEach(() => {
  document.querySelectorAll(`script[src="${SRC}"]`).forEach((s) => s.remove())
  window.dataLayer = undefined
})

it("adds the Google tag once, however many times it is asked, and starts the data layer", () => {
  loadGoogleTag()
  loadGoogleTag()

  expect(document.querySelectorAll(`script[src="${SRC}"]`)).toHaveLength(1)
  expect(window.dataLayer).toHaveLength(1)
})
