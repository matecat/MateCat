import {placeMarkTooltip} from './markTooltip'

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
