// The tooltip of a special-character mark stays inside what clips it. In the cattool the segment list is an overflow
// scroller (.virtual-list): a tooltip centred over a mark near one of its edges was cut off. Here the target pane is put
// in such a scroller.
import {test} from '@playwright/test'
import {TARGET, call, expect, open, value} from './helpers'

const MARK = `${TARGET} [aria-label="Six-per-em space (U+2006)"]`

/** Puts the target pane in a scroller as the segment list is (overflow-x hidden, overflow-y auto). */
const clipTarget = (page, paddingTop) =>
  page.evaluate((padding) => {
    const pane = document.querySelector('[data-testid=target]')
    const scroller = document.createElement('div')
    scroller.dataset.testid = 'scroller'
    scroller.style.cssText = `overflow-x: hidden; overflow-y: auto; padding-top: ${padding}px`
    pane.before(scroller)
    scroller.append(pane)
  }, paddingTop)

/** Makes the scroller end `gap` px after the right side of `selector`. */
const endScrollerAfter = (page, selector, gap) =>
  page.locator(selector).evaluate((el, g) => {
    const scroller = document.querySelector('[data-testid=scroller]')
    const right = el.getBoundingClientRect().right
    scroller.style.width = `${right + g - scroller.getBoundingClientRect().left}px`
  }, gap)

/** Hovers `selector` and waits for its tooltip; returns the boxes of the mark, its tooltip and the scroller. */
const hoverTooltip = async (
  page,
  selector,
  scroller = '[data-testid=scroller]',
) => {
  const mark = page.locator(selector)
  const box = await mark.boundingBox()
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
  await expect
    .poll(() => mark.evaluate((el) => getComputedStyle(el, '::after').opacity))
    .toBe('1')
  return mark.evaluate((el, s) => {
    const rect = (r) => ({
      left: r.left,
      top: r.top,
      right: r.right,
      bottom: r.bottom,
    })
    // the box of the ::after: its offsets from the padding box of the mark, then its transform
    const style = getComputedStyle(el, '::after')
    const px = (v) => parseFloat(v)
    const {e, f} = new DOMMatrixReadOnly(style.transform)
    const r = el.getBoundingClientRect()
    const left = r.left + el.clientLeft + px(style.left) + e
    const top = r.top + el.clientTop + px(style.top) + f
    const width =
      px(style.width) + px(style.paddingLeft) + px(style.paddingRight)
    const height =
      px(style.height) + px(style.paddingTop) + px(style.paddingBottom)
    return {
      mark: rect(r),
      tip: {left, top, right: left + width, bottom: top + height},
      scroller: rect(document.querySelector(s).getBoundingClientRect()),
    }
  }, scroller)
}

const expectInside = (tip, bounds) => {
  expect(tip.left).toBeGreaterThanOrEqual(bounds.left)
  expect(tip.right).toBeLessThanOrEqual(bounds.right)
  expect(tip.top).toBeGreaterThanOrEqual(bounds.top)
  expect(tip.bottom).toBeLessThanOrEqual(bounds.bottom)
}

test.describe('special-character tooltip', () => {
  test('with room around the mark it stays above it, centred', async ({
    page,
  }) => {
    await open(page, 'special')
    await clipTarget(page, 60)
    await call(page, 'setValue', 'un testo un poco più lungo di\u2006prova')
    const {mark, tip, scroller} = await hoverTooltip(page, MARK)
    expectInside(tip, scroller)
    expect(tip.bottom).toBeLessThan(mark.top)
    expect(
      Math.abs((tip.left + tip.right) / 2 - (mark.left + mark.right) / 2),
    ).toBeLessThanOrEqual(1)
  })

  test('near the right edge of the scroller it ends inside it, over the mark', async ({
    page,
  }) => {
    await open(page, 'special')
    await clipTarget(page, 60)
    await call(page, 'setValue', 'un testo un poco più lungo di prova\u2006')
    await endScrollerAfter(page, MARK, 16)
    const {mark, tip, scroller} = await hoverTooltip(page, MARK)
    expectInside(tip, scroller)
    expect(tip.bottom).toBeLessThan(mark.top)
    expect(tip.right).toBeGreaterThan(mark.right)
    // display only: the text is untouched
    expect(await value(page)).toBe('un testo un poco più lungo di prova\u2006')
  })

  test('near the left edge of the scroller it starts inside it, over the mark', async ({
    page,
  }) => {
    await open(page, 'special')
    await clipTarget(page, 60)
    await call(page, 'setValue', '\u2006testo di prova')
    const {mark, tip, scroller} = await hoverTooltip(page, MARK)
    expectInside(tip, scroller)
    expect(tip.bottom).toBeLessThan(mark.top)
    expect(tip.left).toBeLessThan(mark.left)
  })

  test('on the first line at the top of the scroller it shows below the mark', async ({
    page,
  }) => {
    await open(page, 'special')
    await clipTarget(page, 0)
    await call(page, 'setValue', 'un testo un poco più lungo di\u2006prova')
    const {mark, tip, scroller} = await hoverTooltip(page, MARK)
    expectInside(tip, scroller)
    expect(tip.top).toBeGreaterThan(mark.bottom)
  })

  test('a mark of a read-only view near the right edge of the scroller ends inside it', async ({
    page,
  }) => {
    await open(page, 'special')
    // a mark as SegmentView renders it, in a scroller whose root has the handler SegmentView puts on its root
    await page.evaluate(() => {
      const scroller = document.createElement('div')
      scroller.dataset.testid = 'readonly'
      scroller.style.cssText =
        'overflow-x: hidden; overflow-y: auto; padding: 60px 8px 0; width: 320px; text-align: right'
      const view = document.createElement('span')
      const mark = window.__editor.specialCharMark('\u2006')
      const el = document.createElement('span')
      el.className = mark.className
      el.setAttribute('aria-label', mark.title)
      el.append('\u2006')
      view.append('testo di prova', el)
      view.addEventListener('mouseover', window.__editor.markTooltipOnHover)
      scroller.append(view)
      document.body.prepend(scroller)
    })
    const {mark, tip, scroller} = await hoverTooltip(
      page,
      '[data-testid=readonly] .special-char-mark',
      '[data-testid=readonly]',
    )
    expectInside(tip, scroller)
    expect(tip.bottom).toBeLessThan(mark.top)
  })
})
