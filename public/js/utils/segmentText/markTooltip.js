// Placement of the tooltip of a special-character mark (the cattool `[aria-label]` tooltip of
// commons/_aria-label-tooltip.scss). That tooltip is centred above its element and knows nothing of what clips it: a
// mark near an edge of the segment list (an `overflow` scroller) would show it cut off. On hover, before the tooltip
// fades in, the mark gets the `data-tooltip-position` and `data-tooltip-align` that keep it inside. Shared by the
// editor and SegmentView. `start` and `end` are physical, as the boxes they measure: left and right, in RTL text too.

const MARK_SELECTOR = '.special-char-mark[aria-label]'

// Gap between the element and the tooltip (`top: -6px` / `bottom: -6px` of the tooltip styles).
const GAP = 6
// With `data-tooltip-align` the tooltip edge is the side of the mark, or this far past its centre on a narrow mark, so
// that the arrow, centred on the mark, stays inside the tooltip (`min(0px, calc(50% - 8px))` of the tooltip styles).
const ALIGN_INSET = 8

/**
 * Where the tooltip of a mark goes. All rects are viewport boxes `{left, top, right, bottom}`; `tip` is `{width,
 * height}`. Above the mark, or below it when there is no room above and there is below. Centred on it when that fits in
 * `bounds`; otherwise aligned with its right side (`end`, extending to the left) or its left side (`start`), whichever
 * runs out of `bounds` least.
 * @returns {{position: 'top'|'bottom', align: 'center'|'start'|'end'}}
 */
export const placeMarkTooltip = (mark, bounds, tip) => {
  const fitsAbove = mark.top - GAP - tip.height >= bounds.top
  const fitsBelow = mark.bottom + GAP + tip.height <= bounds.bottom
  const position = !fitsAbove && fitsBelow ? 'bottom' : 'top'

  const centre = (mark.left + mark.right) / 2
  // how far each placement runs past the bounds, on either side
  const overflow = (left) =>
    Math.max(0, bounds.left - left) +
    Math.max(0, left + tip.width - bounds.right)
  const candidates = [
    ['center', centre - tip.width / 2],
    ['end', Math.max(mark.right, centre + ALIGN_INSET) - tip.width],
    ['start', Math.min(mark.left, centre - ALIGN_INSET)],
  ]
  const [align] = candidates.reduce((best, next) =>
    overflow(next[1]) < overflow(best[1]) ? next : best,
  )
  return {position, align}
}

/** The visible box of `el`: the viewport cut by every ancestor that clips its overflow. */
const visibleBounds = (el) => {
  const view = el.ownerDocument.defaultView
  const bounds = {
    left: 0,
    top: 0,
    right: view.innerWidth,
    bottom: view.innerHeight,
  }
  for (let node = el.parentElement; node; node = node.parentElement) {
    const {overflowX, overflowY} = view.getComputedStyle(node)
    if (overflowX === 'visible' && overflowY === 'visible') continue
    const box = node.getBoundingClientRect()
    if (overflowX !== 'visible') {
      bounds.left = Math.max(bounds.left, box.left)
      bounds.right = Math.min(bounds.right, box.right)
    }
    if (overflowY !== 'visible') {
      bounds.top = Math.max(bounds.top, box.top)
      bounds.bottom = Math.min(bounds.bottom, box.bottom)
    }
  }
  return bounds
}

/** The border box of the tooltip of `el`, as its `::after` is laid out (it is, while hidden by opacity). */
const tooltipSize = (el) => {
  const style = el.ownerDocument.defaultView.getComputedStyle(el, '::after')
  const px = (value) => parseFloat(value) || 0
  const border = style.boxSizing === 'border-box'
  return {
    width:
      px(style.width) +
      (border ? 0 : px(style.paddingLeft) + px(style.paddingRight)),
    height:
      px(style.height) +
      (border ? 0 : px(style.paddingTop) + px(style.paddingBottom)),
  }
}

/**
 * A delegated `mouseover` handler: on a special-character mark, sets the placement of its tooltip. Display only, it
 * changes no text and no offset.
 */
export const placeMarkTooltipOnHover = (event) => {
  const mark = event.target.closest?.(MARK_SELECTOR)
  if (!mark) return
  const {position, align} = placeMarkTooltip(
    mark.getBoundingClientRect(),
    visibleBounds(mark),
    tooltipSize(mark),
  )
  if (position === 'top') mark.removeAttribute('data-tooltip-position')
  else mark.setAttribute('data-tooltip-position', position)
  if (align === 'center') mark.removeAttribute('data-tooltip-align')
  else mark.setAttribute('data-tooltip-align', align)
}
