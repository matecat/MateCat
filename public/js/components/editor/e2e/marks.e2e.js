// How visible the marks of the special characters are (utils/segmentText/specialChars.js, SpecialCharMarks.scss): the
// narrow spaces and the zero-width characters get room of their own, and the space dot of the show whitespace option
// is easy to see. Layout only exists in a real browser, so these live here and not in Jest.
import {test} from '@playwright/test'
import {TARGET, call, expect, open} from './helpers'

// The spaces a font draws narrower than about 0.4em (Calibri, the cattool font, draws the hair space 0.05em wide).
const NARROW_SPACES = {
  '\u2004': 'Three-per-em space (U+2004)',
  '\u2005': 'Four-per-em space (U+2005)',
  '\u2006': 'Six-per-em space (U+2006)',
  '\u2007': 'Figure space (U+2007)',
  '\u2008': 'Punctuation space (U+2008)',
  '\u2009': 'Thin space (U+2009)',
  '\u200a': 'Hair space (U+200A)',
  '\u202f': 'Narrow non-breaking space (U+202F)',
  '\u205f': 'Medium mathematical space (U+205F)',
}

const ZERO_WIDTH = {
  '\u2060': 'Word joiner (U+2060)',
  '\ufeff': 'Zero-width non-breaking space (U+FEFF)',
  '\u200b': 'Zero-width space (U+200B)',
  '\u200c': 'Zero-width non-joiner (U+200C)',
  '\u200d': 'Zero-width joiner (U+200D)',
  '\u00ad': 'Soft hyphen (U+00AD)',
}

/** The target as `text`, with the `chars` between two words each: `a<ch>b a<ch>b …`. */
const showChars = (page, chars) =>
  call(page, 'setValue', chars.map((ch) => `word${ch}text`).join(' '))

/** Width of each mark (by its tooltip) and the gap between it and the glyphs on either side, in px. */
const markBoxes = (page) =>
  page.locator(TARGET).evaluate((root) => {
    const glyph = (node, last) => {
      const range = document.createRange()
      const i = last ? node.data.length - 1 : 0
      range.setStart(node, i)
      range.setEnd(node, i + 1)
      return range.getBoundingClientRect()
    }
    const fontSize = parseFloat(getComputedStyle(root).fontSize)
    return [...root.querySelectorAll('.special-char-mark[aria-label]')].map(
      (el) => {
        const box = el.getBoundingClientRect()
        // the text nodes right before and after the mark (CodeMirror puts an image buffer next to a widget)
        const texts = []
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
        while (walker.nextNode()) {
          if (!el.contains(walker.currentNode)) texts.push(walker.currentNode)
        }
        const follows = (node) =>
          el.compareDocumentPosition(node) & Node.DOCUMENT_POSITION_FOLLOWING
        const before = texts.filter((node) => !follows(node)).pop()
        const after = texts.find(follows)
        return {
          title: el.getAttribute('aria-label'),
          em: box.width / fontSize,
          gapBefore: before ? box.left - glyph(before, true).right : null,
          gapAfter: after ? glyph(after, false).left - box.right : null,
        }
      },
    )
  })

test.describe('narrow spaces', () => {
  test('every narrow special space is drawn at least about 0.4em wide', async ({
    page,
  }) => {
    await open(page, 'special')
    await showChars(page, Object.keys(NARROW_SPACES))
    const boxes = await markBoxes(page)
    expect(boxes.map((b) => b.title)).toEqual(Object.values(NARROW_SPACES))
    for (const {title, em} of boxes) {
      expect(em, title).toBeGreaterThanOrEqual(0.35)
    }
  })

  // The read-only view holds a mark the way SegmentView renders it: its drawing, then the character.
  // (The editor draws its marks as CodeMirror widgets, with an image buffer on either side: an atomic inline, so a
  // wrap opportunity before and after every mark, the non-breaking ones too. That is CodeMirror's, not the marks'.)
  const BREAKING = [
    '\u2004',
    '\u2005',
    '\u2006',
    '\u2008',
    '\u2009',
    '\u200a',
    '\u205f',
  ]
  const NON_BREAKING = ['\u00a0', '\u2007', '\u202f']
  const name = (ch) => `U+${ch.codePointAt(0).toString(16).toUpperCase()}`
  // `aaaa<ch>bbbbbbbbbbbb` in a box narrower than the text: is the first b on a line below the last a?
  const wrapsAt = (page, ch, inEditor) =>
    page.evaluate(
      ([c, editor]) => {
        const text = 'bbbbbbbbbbbb'
        let box
        if (editor) {
          window.__editor.target.setValue(`aaaa${c}${text}`)
          document.querySelector('[data-testid=target]').style.width = '110px'
          box = document.querySelector('[data-testid=target] .cm-line')
        } else {
          const mark = window.__editor.specialCharMark(c)
          box = document.createElement('div')
          box.style.cssText =
            'width: 90px; font: 16px sans-serif; white-space: pre-wrap; overflow-wrap: break-word'
          const el = document.createElement('span')
          el.className = mark.className
          if (mark.label) {
            const label = document.createElement('span')
            label.className = 'special-char-mark-label'
            label.dataset.label = mark.label
            el.append(label)
          }
          if (mark.shape) {
            const shape = document.createElement('span')
            shape.className = `special-char-mark-${mark.shape}`
            el.append(shape)
          }
          el.append(c)
          box.append('aaaa', el, text)
          document.body.append(box)
        }
        const texts = []
        const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT)
        while (walker.nextNode()) texts.push(walker.currentNode)
        const a = texts.find((n) => n.data === 'aaaa')
        const b = texts.find((n) => n.data.startsWith('b'))
        const top = (node, i) => {
          const range = document.createRange()
          range.setStart(node, i)
          range.setEnd(node, i + 1)
          return range.getBoundingClientRect().top
        }
        const wraps = top(b, 0) > top(a, 3) + 1
        if (!editor) box.remove()
        return wraps
      },
      [ch, inEditor],
    )

  test('in the editor a breaking narrow space still lets the line wrap there', async ({
    page,
  }) => {
    await open(page, 'special')
    const wraps = {}
    for (const ch of BREAKING) wraps[name(ch)] = await wrapsAt(page, ch, true)
    expect(wraps).toEqual(
      Object.fromEntries(BREAKING.map((ch) => [name(ch), true])),
    )
  })

  test('in a read-only view a breaking narrow space lets the line wrap there, a non-breaking one does not', async ({
    page,
  }) => {
    await open(page, 'special')
    const wraps = {}
    for (const ch of [...BREAKING, ...NON_BREAKING]) {
      wraps[name(ch)] = await wrapsAt(page, ch, false)
    }
    expect(wraps).toEqual(
      Object.fromEntries([
        ...BREAKING.map((ch) => [name(ch), true]),
        ...NON_BREAKING.map((ch) => [name(ch), false]),
      ]),
    )
  })

  test('the caret goes before or after a narrow space by click and by arrow key', async ({
    page,
  }) => {
    await open(page, 'special')
    await call(page, 'setValue', 'capello a\u200ab')
    const pos = 'capello a'.length
    const mark = page.locator(`${TARGET} [aria-label="Hair space (U+200A)"]`)
    const box = await mark.boundingBox()
    const head = () =>
      page.evaluate(() => window.__editor.target.view.state.selection.main.head)
    const y = box.y + box.height / 2

    await page.mouse.click(box.x + box.width * 0.2, y)
    expect(await head()).toBe(pos)
    await page.mouse.click(box.x + box.width * 0.8, y)
    expect(await head()).toBe(pos + 1)

    await page.keyboard.press('ArrowLeft')
    expect(await head()).toBe(pos)
    await page.keyboard.press('ArrowRight')
    expect(await head()).toBe(pos + 1)

    // the caret is drawn at the two edges of the mark, a mark's width apart
    const [before, after] = await page.evaluate(
      (p) =>
        [p, p + 1].map(
          (at) => window.__editor.target.view.coordsAtPos(at).left,
        ),
      pos,
    )
    expect(after - before).toBeGreaterThanOrEqual(box.width - 1)
  })
})

test.describe('zero-width characters', () => {
  test('every zero-width mark keeps a gap from the letters on either side', async ({
    page,
  }) => {
    await open(page, 'special')
    await showChars(page, Object.keys(ZERO_WIDTH))
    const boxes = await markBoxes(page)
    expect(boxes.map((b) => b.title)).toEqual(Object.values(ZERO_WIDTH))
    for (const {title, gapBefore, gapAfter} of boxes) {
      expect(gapBefore, title).toBeGreaterThanOrEqual(1)
      expect(gapAfter, title).toBeGreaterThanOrEqual(1)
    }
  })
})

test.describe('show whitespace', () => {
  const TEXT =
    'Spazi normali:  doppio spazio e spazio finale. Seconda riga che va a capo più avanti nel testo'

  test('with the space marks on each ordinary space is wide enough to see, and turning them off puts the text back', async ({
    page,
  }) => {
    await open(page, 'special')
    await call(page, 'setValue', TEXT)
    const glyphs = () =>
      page.locator(TARGET).evaluate((root) => {
        const out = []
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
        while (walker.nextNode()) {
          const node = walker.currentNode
          for (let i = 0; i < node.data.length; i++) {
            if (node.data[i] === ' ') continue
            const range = document.createRange()
            range.setStart(node, i)
            range.setEnd(node, i + 1)
            const {left, top} = range.getBoundingClientRect()
            out.push({left, top})
          }
        }
        return out
      })
    const before = await glyphs()
    await call(page, 'setShowWhitespace', true)
    const marks = page.locator(`${TARGET} .special-char-space`)
    await expect(marks).toHaveCount(TEXT.split(' ').length - 1)
    const fontSize = await page
      .locator(TARGET)
      .evaluate((el) => parseFloat(getComputedStyle(el).fontSize))
    const widths = await marks.evaluateAll((els) =>
      els.map((el) => el.getBoundingClientRect().width),
    )
    widths.forEach((width) =>
      expect(width / fontSize).toBeGreaterThanOrEqual(0.35),
    )
    // off again: the same lines, and on each the same places (text split around a mark can move by up to a pixel:
    // WebKit snaps each run of text to whole pixels)
    await call(page, 'setShowWhitespace', false)
    await expect(marks).toHaveCount(0)
    const after = await glyphs()
    expect(after).toHaveLength(before.length)
    after.forEach(({left, top}, i) => {
      expect(top).toBe(before[i].top)
      expect(Math.abs(left - before[i].left)).toBeLessThanOrEqual(1)
    })
  })

  test('the space dot is drawn with a visible amount of ink', async ({
    page,
  }) => {
    await open(page, 'special')
    await call(page, 'setValue', 'uno due')
    await call(page, 'setShowWhitespace', true)
    const mark = page.locator(`${TARGET} .special-char-space`)
    const box = await mark.boundingBox()
    const fontSize = await page
      .locator(TARGET)
      .evaluate((el) => parseFloat(getComputedStyle(el).fontSize))
    // the space and a little of the letters around it: the letters are black, only the dot is blue
    const png = await page.screenshot({
      clip: {
        x: box.x - fontSize * 0.3,
        y: box.y,
        width: box.width + fontSize * 0.6,
        height: box.height,
      },
    })
    const ink = await page.evaluate(async (data) => {
      const img = new Image()
      img.src = `data:image/png;base64,${data}`
      await img.decode()
      const canvas = document.createElement('canvas')
      canvas.width = img.width
      canvas.height = img.height
      const ctx = canvas.getContext('2d')
      ctx.drawImage(img, 0, 0)
      const {data: px} = ctx.getImageData(0, 0, img.width, img.height)
      let sum = 0
      for (let i = 0; i < px.length; i += 4) {
        // how blue the pixel is: 0 on white, gray or black
        sum += Math.max(0, px[i + 2] - px[i]) / 255
      }
      return sum
    }, png.toString('base64'))
    // a dot of about 0.175em across, in blue and not bold: at 16px some 6 full pixels of ink (the old dot had about 3)
    expect(ink).toBeGreaterThanOrEqual(((fontSize * 0.175) ** 2 * Math.PI) / 4)
  })
})
