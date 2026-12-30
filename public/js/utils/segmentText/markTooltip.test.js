import {placeMarkTooltip, placeMarkTooltipOnHover} from './markTooltip'

// A segment column 400px wide and 300px high, a tooltip 180 x 26 (a mark title at the cattool tooltip font).
const BOUNDS = {left: 0, top: 0, right: 400, bottom: 300}
const TIP = {width: 180, height: 26}
const mark = (left, top, width = 6, height = 20) => ({
  left,
  top,
  right: left + width,
  bottom: top + height,
})

describe('placeMarkTooltip', () => {
  test('with room all around, above the mark and centred on it', () => {
    expect(placeMarkTooltip(mark(200, 100), BOUNDS, TIP)).toEqual({
      position: 'top',
      align: 'center',
    })
  })

  test('near the right edge, aligned to the end of the mark', () => {
    expect(placeMarkTooltip(mark(370, 100), BOUNDS, TIP)).toEqual({
      position: 'top',
      align: 'end',
    })
  })

  test('near the left edge, aligned to the start of the mark', () => {
    expect(placeMarkTooltip(mark(10, 100), BOUNDS, TIP)).toEqual({
      position: 'top',
      align: 'start',
    })
  })

  test('on the first line, below the mark', () => {
    expect(placeMarkTooltip(mark(200, 10), BOUNDS, TIP)).toEqual({
      position: 'bottom',
      align: 'center',
    })
  })

  test('with no room above nor below, above the mark as by default', () => {
    expect(
      placeMarkTooltip(mark(200, 10), {...BOUNDS, bottom: 50}, TIP),
    ).toEqual({position: 'top', align: 'center'})
  })

  test('just enough room above stays above', () => {
    // 26px of tooltip and the 6px gap above a mark at 32
    expect(placeMarkTooltip(mark(200, 32), BOUNDS, TIP).position).toBe('top')
    expect(placeMarkTooltip(mark(200, 31), BOUNDS, TIP).position).toBe('bottom')
  })

  test('a tooltip wider than the column is aligned where it runs out least', () => {
    const wide = {width: 500, height: 26}
    expect(placeMarkTooltip(mark(20, 100), BOUNDS, wide).align).toBe('start')
    expect(placeMarkTooltip(mark(380, 100), BOUNDS, wide).align).toBe('end')
  })
})

// jsdom lays nothing out: the boxes a browser would measure are set on the elements, the tooltip (the `::after` of the
// mark, which jsdom does not compute) gets the size the cattool tooltip styles give it, and an overflow nobody set is
// `visible`, as a browser computes it (jsdom leaves it empty).
describe('placeMarkTooltipOnHover', () => {
  let getComputedStyle
  const overflowOf = (el) => {
    const {overflowX, overflowY} = getComputedStyle.call(window, el)
    return {
      overflowX: overflowX || 'visible',
      overflowY: overflowY || 'visible',
    }
  }
  beforeEach(() => {
    getComputedStyle = window.getComputedStyle
    window.innerWidth = 1000
    window.innerHeight = 800
    jest.spyOn(window, 'getComputedStyle').mockImplementation((el, pseudo) =>
      pseudo === '::after'
        ? {
            width: '160px',
            height: '16px',
            paddingLeft: '10px',
            paddingRight: '10px',
            paddingTop: '5px',
            paddingBottom: '5px',
            boxSizing: 'content-box',
          }
        : overflowOf(el),
    )
  })
  afterEach(() => {
    jest.restoreAllMocks()
    document.body.innerHTML = ''
  })

  const boxAt = (el, {left, top, width, height}) => {
    el.getBoundingClientRect = () => ({
      left,
      top,
      right: left + width,
      bottom: top + height,
      width,
      height,
    })
  }

  // a segment list scroller 400 x 300 at the top left of the page, a mark in it and the label child of the mark
  const render = ({
    markLeft,
    markTop,
    overflowX = 'hidden',
    overflowY = 'auto',
  }) => {
    const scroller = document.createElement('div')
    scroller.style.overflowX = overflowX
    scroller.style.overflowY = overflowY
    scroller.innerHTML =
      '<div class="line">text <span class="special-char-mark special-char-mark-space" aria-label="Thin space (U+2009)">' +
      '<span class="special-char-mark-label"></span>\u2009</span> text</div>'
    document.body.appendChild(scroller)
    boxAt(scroller, {left: 0, top: 0, width: 400, height: 300})
    const mark = scroller.querySelector('.special-char-mark')
    boxAt(mark, {left: markLeft, top: markTop, width: 6, height: 20})
    return {mark, label: mark.querySelector('.special-char-mark-label')}
  }
  const hover = (target) => placeMarkTooltipOnHover({target})

  test('near the right edge of the list the tooltip is aligned to the end of the mark, above it', () => {
    const {mark} = render({markLeft: 380, markTop: 100})
    hover(mark)
    expect(mark).toHaveAttribute('data-tooltip-align', 'end')
    expect(mark).not.toHaveAttribute('data-tooltip-position')
  })

  test('hovering a part of the mark places the tooltip of the mark', () => {
    const {mark, label} = render({markLeft: 10, markTop: 100})
    hover(label)
    expect(mark).toHaveAttribute('data-tooltip-align', 'start')
  })

  test('on the first line of the list the tooltip goes below the mark', () => {
    const {mark} = render({markLeft: 200, markTop: 4})
    hover(mark)
    expect(mark).toHaveAttribute('data-tooltip-position', 'bottom')
    expect(mark).not.toHaveAttribute('data-tooltip-align')
  })

  test('a container that clips nothing does not bound the tooltip: the page does', () => {
    // at 380 in a 400px column the tooltip would run out of the column, but the column does not clip and the page is
    // 1000px wide
    const {mark} = render({
      markLeft: 380,
      markTop: 100,
      overflowX: 'visible',
      overflowY: 'visible',
    })
    hover(mark)
    expect(mark).not.toHaveAttribute('data-tooltip-align')
  })

  test('a placement that is no longer needed is taken off when the mark is hovered again', () => {
    const {mark} = render({markLeft: 380, markTop: 4})
    hover(mark)
    expect(mark).toHaveAttribute('data-tooltip-align', 'end')
    expect(mark).toHaveAttribute('data-tooltip-position', 'bottom')
    boxAt(mark, {left: 200, top: 100, width: 6, height: 20})
    hover(mark)
    expect(mark).not.toHaveAttribute('data-tooltip-align')
    expect(mark).not.toHaveAttribute('data-tooltip-position')
  })

  test('a tooltip sized with border-box is not grown by its padding', () => {
    // 380 wide with its padding included: centred on a mark at 200 it fits the 400px column only without extra padding
    window.getComputedStyle.mockImplementation((el, pseudo) =>
      pseudo === '::after'
        ? {
            width: '390px',
            height: '26px',
            paddingLeft: '10px',
            paddingRight: '10px',
            paddingTop: '5px',
            paddingBottom: '5px',
            boxSizing: 'border-box',
          }
        : overflowOf(el),
    )
    const {mark} = render({markLeft: 197, markTop: 100})
    hover(mark)
    expect(mark).not.toHaveAttribute('data-tooltip-align')
  })

  test('hovering anything else changes nothing', () => {
    const {mark} = render({markLeft: 380, markTop: 4})
    hover(mark.parentElement)
    expect(mark).not.toHaveAttribute('data-tooltip-align')
    expect(mark).not.toHaveAttribute('data-tooltip-position')
  })
})
