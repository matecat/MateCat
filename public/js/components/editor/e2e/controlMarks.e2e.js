// The marks of the bidi marks, the non-breaking hyphen, the quads and the carriage return
// (utils/segmentText/specialChars.js, SpecialCharMarks.scss, Tag.scss), and the dots of a run of spaces in a read-only
// view: what they look like and that they change nothing in the text, its order or its value. Layout and bidi
// ordering only exist in a real browser, so these live here and not in Jest.
import {test} from '@playwright/test'
import {TARGET, call, expect, open, value} from './helpers'

const BLUE = 'rgb(0, 153, 204)'

/** The cattool tooltip of an element (its `::after`, see commons/_aria-label-tooltip.scss): text and opacity. */
const tooltip = (locator) =>
  locator.evaluate((el) => {
    const after = getComputedStyle(el, '::after')
    return {text: after.content, opacity: after.opacity}
  })

/** Moves the mouse over the middle of an element (no actionability wait: a mark is a few pixels wide). */
const hover = async (page, locator) => {
  const box = await locator.boundingBox()
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
}

const BIDI_MARKS = [
  ['\u200e', 'special-char-lrm', '\u21b1', 'Left-to-right mark (U+200E)'],
  ['\u200f', 'special-char-rlm', '\u21b0', 'Right-to-left mark (U+200F)'],
  ['\u061c', 'special-char-alm', '\u21b0', 'Arabic letter mark (U+061C)'],
]

test.describe('bidi marks', () => {
  test('each is the blue hook arrow of its direction and its tooltip, and none is a red CodeMirror bullet', async ({
    page,
  }) => {
    await open(page)
    const text = BIDI_MARKS.map(([ch], i) => `abc${ch}(${i})`).join(' ')
    await call(page, 'setValue', text)
    for (const [, className, arrow, title] of BIDI_MARKS) {
      const mark = page.locator(`${TARGET} .${className}`)
      await expect(mark).toHaveCount(1)
      const drawn = await mark
        .locator('.special-char-mark-label')
        .evaluate((el) => {
          const style = getComputedStyle(el)
          const before = getComputedStyle(el, '::before')
          const {width, height} = el.getBoundingClientRect()
          return {
            glyph: before.content,
            color: before.color,
            transform: style.transform,
            width,
            height,
          }
        })
      expect(drawn).toEqual({
        glyph: JSON.stringify(arrow),
        color: BLUE,
        // drawn at its own width: nothing to take back from the letters around it
        transform: 'none',
        width: expect.any(Number),
        height: expect.any(Number),
      })
      expect(drawn.width).toBeGreaterThan(4)
      expect(drawn.height).toBeGreaterThan(8)
      // over the hook the translator sees (bidi ordering can put the mark's character away from it)
      await hover(page, mark.locator('.special-char-mark-label'))
      await expect
        .poll(() => tooltip(mark))
        .toEqual({text: JSON.stringify(title), opacity: '1'})
    }
    // no character is left to CodeMirror's own mark (a red bullet)
    await expect(
      page.locator(`${TARGET} .cm-specialChar:not(.special-char-mark)`),
    ).toHaveCount(0)
    expect(await value(page)).toBe(text)
  })

  // Whether `mark` is right of `ref` on screen in the editor, and in a plain element of the same direction that holds
  // the same text (the browser's own bidi ordering).
  const order = (page, text, dir, mark, ref) =>
    page.evaluate(
      ([t, d, m, r]) => {
        const x = (root, ch) => {
          const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
          while (walker.nextNode()) {
            const node = walker.currentNode
            const i = node.data.indexOf(ch)
            if (i >= 0) {
              const range = document.createRange()
              range.setStart(node, i)
              range.setEnd(node, i + 1)
              const {left, right} = range.getBoundingClientRect()
              return (left + right) / 2
            }
          }
          throw new Error(`"${ch}" is not rendered`)
        }
        window.__editor.target.setValue(t, {undoable: false})
        const line = document.querySelector('[data-testid=target] .cm-line')
        const plain = document.createElement('div')
        plain.dir = d
        plain.textContent = t
        document.body.append(plain)
        const result = {
          editor: x(line, m) > x(line, r),
          browser: x(plain, m) > x(plain, r),
        }
        plain.remove()
        return result
      },
      [text, dir, mark, ref],
    )

  test('a bidi control still orders the text after it as the character does', async ({
    page,
  }) => {
    // [text, a character, one that the control puts on its right]: with no control the first is the one on the right. The
    // character is a letter: WebKit measures a neutral next to a control wrong, in plain text too.
    for (const [text, mark, ref] of [
      ['ab\u202ecd', 'd', 'c'],
      ['a\u202b\u05d0 b', 'b', '\u05d0'],
      ['a\u2067\u05d0 b', 'b', '\u05d0'],
      ['a\u2068\u05d0 b', 'b', '\u05d0'],
    ]) {
      await open(page)
      expect(await order(page, text, 'ltr', mark, ref)).toEqual({
        editor: false,
        browser: false,
      })
      expect(await value(page)).toBe(text)
      const without = text.replace(/[\u202b\u202e\u2067\u2068]/, '')
      expect(await order(page, without, 'ltr', mark, ref)).toEqual({
        editor: true,
        browser: true,
      })
    }
  })

  test('a bidi mark still orders the text around it as the character does', async ({
    page,
  }) => {
    // [fixture, its direction, text, the neutral that the bidi mark moves, a letter of the run next to it]
    const cases = [
      ['rtl', 'rtl', 'abc!\u200e', '!', 'c'],
      ['basic', 'ltr', '\u05e9\u05dc\u05d5\u05dd!\u200f', '!', '\u05e9'],
      ['basic', 'ltr', '\u0633\u0644\u0627\u0645!\u061c', '!', '\u0633'],
    ]
    for (const [fixture, dir, text, mark, ref] of cases) {
      await open(page, fixture)
      const withMark = await order(page, text, dir, mark, ref)
      // the editor orders the text as the browser does with the character in it
      expect(withMark.editor).toBe(withMark.browser)
      // and the case is one where the character changes the order: without it the neutral goes the other way
      const without = await order(page, text.slice(0, -1), dir, mark, ref)
      expect(without.editor).toBe(without.browser)
      expect(without.browser).not.toBe(withMark.browser)
      expect(await value(page)).toBe(text.slice(0, -1))
    }
  })
})

test.describe('control characters', () => {
  test('each is a blue box with its abbreviation or code and its tooltip, and none is a red CodeMirror bullet', async ({
    page,
  }) => {
    await open(page)
    const marks = [
      ['\u202a', 'LRE', 'Left-to-right embedding (U+202A)'],
      ['\u2069', 'PDI', 'Pop directional isolate (U+2069)'],
      ['\u0007', 'BEL', 'Bell (U+0007)'],
      ['\u0085', '0085', 'Control character (U+0085)'],
    ]
    const text = marks.map(([ch], i) => `abc${ch}(${i})`).join(' ')
    await call(page, 'setValue', text)
    for (const [, label, title] of marks) {
      const mark = page.locator(
        `${TARGET} .cm-specialChar[aria-label="${title}"]`,
      )
      await expect(mark).toHaveCount(1)
      // the box is the mark, or the label of a bidi control
      const drawn = await mark.evaluate((el) => {
        const part = el.querySelector('.special-char-mark-label')
        const box = el.matches('.special-char-mark-bidi-control') ? part : el
        const style = getComputedStyle(box)
        const before = getComputedStyle(part, '::before')
        return {
          label: before.content,
          color: before.color,
          border: `${style.borderTopWidth} ${style.borderTopStyle} ${style.borderTopColor}`,
        }
      })
      expect(drawn).toEqual({
        label: JSON.stringify(label),
        color: BLUE,
        border: `1px solid ${BLUE}`,
      })
      await hover(page, mark.locator('.special-char-mark-label'))
      await expect
        .poll(() => tooltip(mark))
        .toEqual({text: JSON.stringify(title), opacity: '1'})
    }
    await expect(
      page.locator(`${TARGET} .cm-specialChar:not(.special-char-mark)`),
    ).toHaveCount(0)
    expect(await value(page)).toBe(text)
  })
})

test.describe('bidi marks next to letters', () => {
  // How far the hook reaches over the letter nearest to it, in px (above 0: a letter is drawn over the hook)
  const overlaps = (page) =>
    page.evaluate((target) => {
      const pane = document.querySelector(target)
      return [...pane.querySelectorAll('.special-char-mark-bidi')].map(
        (mark) => {
          const hook = mark
            .querySelector('.special-char-mark-label')
            .getBoundingClientRect()
          let most = -Infinity
          const walker = document.createTreeWalker(
            mark.closest('.cm-line'),
            NodeFilter.SHOW_TEXT,
          )
          for (let node; (node = walker.nextNode());) {
            if (mark.contains(node)) continue
            for (let i = 0; i < node.length; i++) {
              if (/\s/.test(node.data[i])) continue
              const range = document.createRange()
              range.setStart(node, i)
              range.setEnd(node, i + 1)
              const box = range.getBoundingClientRect()
              if (!box.width) continue
              most = Math.max(
                most,
                Math.min(box.right, hook.right) - Math.max(box.left, hook.left),
              )
            }
          }
          return most
        },
      )
    }, TARGET)

  test('no letter is drawn over the hook, in a left-to-right or a right-to-left line', async ({
    page,
  }) => {
    for (const [fixture, text] of [
      ['rtl', '\u05de\u05e7\u05e3 \u200eS-1024 \u05d1\u05dc\u05d4'],
      ['rtl', 'abc\u200f(1) \u05de\u05e7\u05e3\u200f\u05d1\u05dc\u05d4'],
      ['basic', 'abc\u200e(0) abc\u200f(1) abc\u061c(2) W\u200eW'],
    ]) {
      await open(page, fixture)
      await call(page, 'setValue', text)
      const each = await overlaps(page)
      expect(each.length).toBeGreaterThan(0)
      for (const px of each) expect(px).toBeLessThanOrEqual(0)
    }
  })
})

test.describe('glyphs and spaces that look like others', () => {
  test('the non-breaking hyphen keeps its width and gets a small blue \u00b0 above it', async ({
    page,
  }) => {
    await open(page)
    await call(page, 'setValue', 'e\u2011mail')
    const mark = page.locator(`${TARGET} .special-char-nb-hyphen`)
    const {glyph, color, label, hyphen, width, plain, ink, text} =
      await mark.evaluate((el) => {
        const labelEl = el.querySelector('.special-char-mark-label')
        const before = getComputedStyle(labelEl, '::before')
        const range = document.createRange()
        range.selectNodeContents(el.lastChild)
        const ctx = document.createElement('canvas').getContext('2d')
        ctx.font = getComputedStyle(el).font
        return {
          glyph: before.content,
          color: before.color,
          label: labelEl.getBoundingClientRect().toJSON(),
          hyphen: range.getBoundingClientRect().toJSON(),
          width: el.getBoundingClientRect().width,
          plain: ctx.measureText('\u2011').width,
          ink: getComputedStyle(el).color,
          text: getComputedStyle(el.closest('.cm-line')).color,
        }
      })
    expect(glyph).toBe('"\u00b0"')
    expect(color).toBe(BLUE)
    // the hyphen itself is text: the color of the line, not CodeMirror's red for its special characters
    expect(ink).toBe(text)
    // over the hyphen: centred on it, and its top above the top of the hyphen's line box
    expect(
      Math.abs(
        (label.left + label.right) / 2 - (hyphen.left + hyphen.right) / 2,
      ),
    ).toBeLessThan(1)
    expect(label.top).toBeLessThan(hyphen.top)
    // the mark is as wide as the hyphen alone
    expect(Math.abs(width - plain)).toBeLessThan(0.5)
    await hover(page, mark)
    await expect
      .poll(() => tooltip(mark))
      .toEqual({text: '"Non-breaking hyphen (U+2011)"', opacity: '1'})
    expect(await value(page)).toBe('e\u2011mail')
  })

  test('the en quad and the em quad keep their width and show the bracket of the typographic spaces', async ({
    page,
  }) => {
    await open(page)
    await call(page, 'setValue', 'a\u2000b\u2001c')
    const marks = page.locator(`${TARGET} .special-char-typographic-space`)
    await expect(marks).toHaveCount(2)
    const boxes = await marks.evaluateAll((els) =>
      els.map((el) => {
        const ctx = document.createElement('canvas').getContext('2d')
        ctx.font = getComputedStyle(el).font
        const bracket = el.querySelector('.special-char-mark-bracket')
        return {
          title: el.getAttribute('aria-label'),
          width: el.getBoundingClientRect().width,
          plain: ctx.measureText(el.lastChild.nodeValue).width,
          bracket: bracket.getBoundingClientRect().width,
          color: getComputedStyle(bracket).borderLeftColor,
        }
      }),
    )
    expect(boxes.map(({title}) => title)).toEqual([
      'En quad (U+2000)',
      'Em quad (U+2001)',
    ])
    for (const {width, plain, bracket, color} of boxes) {
      expect(Math.abs(width - plain)).toBeLessThan(0.5)
      expect(bracket).toBeGreaterThan(width - 1)
      expect(color).toBe(BLUE)
    }
    expect(await value(page)).toBe('a\u2000b\u2001c')
  })
})

test.describe('carriage return', () => {
  const CHIP = `${TARGET} .tag-cr`

  test('the chip is a blue boxed CR with its tooltip, not the line feed glyph, and is still a tag', async ({
    page,
  }) => {
    await open(page)
    await call(page, 'setValue', 'a##$_0D$##b')
    const chip = page.locator(CHIP)
    const mark = chip.locator('.special-char-mark-separator')
    const drawn = await chip.evaluate((el) => {
      const box = el.querySelector('.special-char-mark-separator')
      const label = box.querySelector('.special-char-mark-label')
      return {
        background: getComputedStyle(el).backgroundColor,
        chipBorder: getComputedStyle(el).borderTopStyle,
        chipGlyph: getComputedStyle(el, '::after').content,
        glyph: getComputedStyle(label, '::before').content,
        color: getComputedStyle(label, '::before').color,
        border: `${getComputedStyle(box).borderTopStyle} ${getComputedStyle(box).borderTopColor}`,
      }
    })
    expect(drawn).toEqual({
      background: 'rgba(0, 0, 0, 0)',
      chipBorder: 'none',
      chipGlyph: 'none',
      glyph: '"CR"',
      color: BLUE,
      border: `solid ${BLUE}`,
    })
    await hover(page, mark)
    await expect
      .poll(() => tooltip(mark))
      .toEqual({text: '"Carriage return"', opacity: '1'})
    // a click selects the tag, as on any chip
    await chip.click()
    const clicks = await page.evaluate(() =>
      window.__editor.events.filter((e) => e.name === 'tagClick'),
    )
    expect(clicks.at(-1).payload.name).toBe('carriageReturn')
    expect(await value(page)).toBe('a##$_0D$##b')
  })
})

test.describe('a run of spaces in a read-only view (show whitespace)', () => {
  // The spaces as SegmentView renders them with the option on: one mark per space, in an element whose white-space is
  // normal (the closed segments), so the browser would collapse a run of them.
  const readOnly = (page, spaces, width) =>
    page.evaluate(
      ([n, w]) => {
        const mark = window.__editor.specialCharMark(' ', {
          showWhitespace: true,
        })
        const box = document.createElement('div')
        box.dataset.testid = 'read-only'
        box.style.cssText = `font: 16px sans-serif; white-space: normal; width: ${w}px`
        const words = []
        for (let i = 0; i < 6; i++) words.push(`parola${i}`)
        words.forEach((word, i) => {
          if (i) {
            for (let s = 0; s < n; s++) {
              const el = document.createElement('span')
              el.className = mark.className
              const label = document.createElement('span')
              label.className = 'special-char-mark-label'
              label.dataset.label = mark.label
              el.append(label, ' ')
              box.append(el)
            }
          }
          box.append(word)
        })
        document.body.append(box)
        const ctx = document.createElement('canvas').getContext('2d')
        ctx.font = getComputedStyle(box).font
        return {
          space: ctx.measureText(' ').width,
          marks: [...box.querySelectorAll('.special-char-space')].map((el) => {
            const style = getComputedStyle(el)
            return {
              width: el.getBoundingClientRect().width,
              padding:
                parseFloat(style.paddingLeft) + parseFloat(style.paddingRight),
              dot: el
                .querySelector('.special-char-mark-label')
                .getBoundingClientRect()
                .toJSON(),
            }
          }),
          lines: new Set(
            [...box.childNodes]
              .filter((node) => node.nodeType === Node.TEXT_NODE)
              .map((node) => {
                const range = document.createRange()
                range.selectNodeContents(node)
                return Math.round(range.getBoundingClientRect().top)
              }),
          ).size,
        }
      },
      [spaces, width],
    )

  test('each space of a run keeps its own width, so the dots sit side by side and never pile up', async ({
    page,
  }) => {
    await open(page)
    const {space, marks} = await readOnly(page, 5, 2000)
    expect(marks).toHaveLength(25)
    for (const {width, padding} of marks) {
      expect(width).toBeGreaterThanOrEqual(space + padding - 0.5)
    }
    // within a run, each dot is right of the one before, with no overlap
    for (let run = 0; run < 5; run++) {
      const dots = marks.slice(run * 5, run * 5 + 5).map(({dot}) => dot)
      for (let i = 1; i < dots.length; i++) {
        expect(dots[i].left).toBeGreaterThanOrEqual(dots[i - 1].right - 0.5)
      }
    }
  })

  test('a long line still wraps at a run of marked spaces', async ({page}) => {
    await open(page)
    const {lines} = await readOnly(page, 3, 160)
    expect(lines).toBeGreaterThan(1)
  })
})
