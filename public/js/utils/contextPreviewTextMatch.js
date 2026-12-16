/**
 * Attribute that tagSegments writes on an element to record which segment
 * SIDs it belongs to.
 */
export const SEGMENT_SIDS_ATTR = 'data-context-sids'

/**
 * Selector for block-level elements that correspond to XLIFF trans-units.
 * Okapi treats these as segment boundaries; inline elements (a, span,
 * strong, etc.) become <g> tags *inside* a trans-unit and must NOT appear
 * here.
 *
 * `div` is included because Okapi extracts text from <div> elements that
 * contain only inline content (e.g. `<div><a>Surfing</a></div>`).
 * Outer wrapper <div> elements are not a problem because we skip elements
 * that already contain tagged descendants (longest-first processing).
 */
export const BLOCK_SELECTOR =
  'p, h1, h2, h3, h4, h5, h6, li, td, th, div, title'

/**
 * Return the first untagged block element whose normalised text equals
 * `searchText`, or null. With `allowTagged`, elements that are already
 * tagged are considered too.
 */
export const findElementByTextMatch = (
  container,
  searchText,
  {allowTagged = false} = {},
) => {
  if (!container || !searchText) return null
  const needle = searchText.replace(/\s+/g, ' ').trim().toLowerCase()
  if (!needle) return null
  for (const el of container.querySelectorAll(BLOCK_SELECTOR)) {
    if (!allowTagged && el.hasAttribute(SEGMENT_SIDS_ATTR)) continue
    if (el.querySelector(`[${SEGMENT_SIDS_ATTR}]`)) continue
    const text = el.textContent.replace(/\s+/g, ' ').trim().toLowerCase()
    if (text === needle) return el
  }
  return null
}
