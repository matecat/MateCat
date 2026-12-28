import {createSegmentEditor} from './createSegmentEditor'
import {SEARCH_LAYER, setLayer} from './layers'
import {
  LINE_BREAK,
  SPECIAL_CHARS,
} from '../../../utils/segmentText/specialChars'

// jsdom has no layout: CodeMirror only needs these to exist. Nothing here asserts caret geometry.
beforeAll(() => {
  const rect = {left: 0, right: 0, top: 0, bottom: 0, width: 0, height: 0}
  Range.prototype.getClientRects = () => []
  Range.prototype.getBoundingClientRect = () => rect
})

let editors = []
const mount = (value, options = {}) => {
  const parent = document.body.appendChild(document.createElement('div'))
  const editor = createSegmentEditor({parent, value, ...options})
  editors.push(editor)
  return editor
}
afterEach(() => {
  editors.forEach((e) => e.destroy())
  editors = []
  document.body.innerHTML = ''
})

describe('invisible characters (display only)', () => {
  test('an nbsp shows as the cattool ° mark over the nbsp itself, and the document keeps the nbsp', () => {
    const editor = mount('a##$_A0$##b')
    const mark = editor.view.contentDOM.querySelector('.cm-specialChar')
    expect(mark).toHaveClass('special-char-nbsp')
    // the mark keeps the nbsp width
    expect(mark.lastChild.nodeValue).toBe('\u00a0')
    // The ° is a child element, never a pseudo-element of the mark: the cattool tooltip owns ::before/::after of
    // every [aria-label] element and hid it (opacity 0 until hover).
    const label = mark.querySelector(':scope > .special-char-mark-label')
    expect(label.dataset.label).toBe('°')
    expect(label).toHaveAttribute('aria-hidden', 'true')
    expect(mark.dataset.label).toBeUndefined()
    // only the cattool tooltip: a native title would show a second one
    expect(mark).toHaveAttribute('aria-label', 'Non-breaking space (U+00A0)')
    expect(mark).not.toHaveAttribute('title')
    expect(editor.getValue()).toBe('a##$_A0$##b')
  })

  test('a typed degree sign is plain text with no mark, an nbsp next to it is marked', () => {
    const editor = mount('25°C##$_A0$##x')
    const marks = editor.view.contentDOM.querySelectorAll('.cm-specialChar')
    expect(marks).toHaveLength(1)
    expect(marks[0]).toHaveClass('special-char-nbsp')
    expect(editor.view.contentDOM).toHaveTextContent('25°C')
    expect(editor.getValue()).toBe('25°C##$_A0$##x')
  })

  test('a tab is marked, and the document keeps the tab', () => {
    const editor = mount('a##$_09$##b')
    expect(editor.view.contentDOM.querySelectorAll('.cm-tab')).toHaveLength(1)
    expect(editor.getValue()).toBe('a##$_09$##b')
  })

  test('a word joiner is marked, is no tag chip, and the document keeps the character', () => {
    const editor = mount('a\u2060b')
    const mark = editor.view.contentDOM.querySelector('.cm-specialChar')
    expect(mark).toHaveClass('special-char-word-joiner')
    expect(editor.view.contentDOM.querySelector('.tag')).toBeNull()
    expect(editor.getValue()).toBe('a\u2060b')
  })

  test.each(Object.entries(SPECIAL_CHARS))(
    '%j gets its own mark and tooltip, and the document keeps the character',
    (ch, {className, title, label, shape, keepsWidth}) => {
      const editor = mount(`a${ch}b`)
      const marks = editor.view.contentDOM.querySelectorAll('.cm-specialChar')
      expect(marks).toHaveLength(1)
      expect(marks[0].className).toBe(`cm-specialChar ${className}`)
      expect(marks[0]).toHaveAttribute('aria-label', title)
      expect(marks[0]).not.toHaveAttribute('title')
      // a space keeps its width by holding itself; a zero-width character is replaced by its mark
      expect(marks[0].lastChild?.nodeValue ?? '').toBe(keepsWidth ? ch : '')
      // the drawing is child elements that hold no text: the mark reads as the character alone, or as nothing
      const parts = [...marks[0].children].map((el) => el.className)
      expect(parts).toEqual(
        [
          label && 'special-char-mark-label',
          shape && `special-char-mark-${shape}`,
        ].filter(Boolean),
      )
      for (const el of marks[0].children) expect(el).toBeEmptyDOMElement()
      expect(editor.view.state.doc.toString()).toBe(`a${ch}b`)
    },
  )

  test('no character is left to the red bullet of CodeMirror', () => {
    // what CodeMirror takes as special (its `Specials`), but the line breaks, which never are text of a line
    const ranges = [
      [0x00, 0x08],
      [0x0b, 0x0c],
      [0x0e, 0x1f],
      [0x7f, 0x9f],
      [0xad, 0xad],
      [0x061c, 0x061c],
      [0x200b, 0x200b],
      [0x200e, 0x200f],
      [0x2028, 0x2029],
      [0x202d, 0x202e],
      [0x2066, 0x2067],
      [0x2069, 0x2069],
      [0xfeff, 0xfeff],
      [0xfff9, 0xfffc],
    ]
    const text = ranges
      .flatMap(([from, to]) =>
        Array.from({length: to - from + 1}, (_, i) =>
          String.fromCharCode(from + i),
        ),
      )
      .join('')
    const editor = mount(text)
    const marks = [
      ...editor.view.contentDOM.querySelectorAll('.cm-specialChar'),
    ]
    expect(marks).toHaveLength(text.length)
    for (const mark of marks) expect(mark).toHaveClass('special-char-mark')
    expect(editor.getValue()).toBe(text)
  })

  test('a bidi control shows its abbreviation and stays in the line, to order the text around it', () => {
    const editor = mount('ab\u202ecd')
    const mark = editor.view.contentDOM.querySelector('.cm-specialChar')
    expect(mark).toHaveClass('special-char-mark-bidi-control')
    expect(
      mark.querySelector(':scope > .special-char-mark-label'),
    ).toHaveAttribute('data-label', 'RLO')
    expect(mark.lastChild.nodeValue).toBe('\u202e')
  })

  test.each([
    ['\u200e', 'special-char-lrm', '\u21b1', 'Left-to-right mark (U+200E)'],
    ['\u200f', 'special-char-rlm', '\u21b0', 'Right-to-left mark (U+200F)'],
    ['\u061c', 'special-char-alm', '\u21b0', 'Arabic letter mark (U+061C)'],
  ])(
    'the bidi mark %j is the hook arrow of its direction, holds the character, and is no CodeMirror bullet',
    (ch, className, arrow, title) => {
      const editor = mount(`abc${ch}(1)`)
      const marks = editor.view.contentDOM.querySelectorAll('.cm-specialChar')
      expect(marks).toHaveLength(1)
      expect(marks[0]).toHaveClass('special-char-mark-bidi', className)
      expect(marks[0]).toHaveAttribute('aria-label', title)
      expect(
        marks[0].querySelector(':scope > .special-char-mark-label'),
      ).toHaveAttribute('data-label', arrow)
      // the character stays in the line, so it still orders the text around it; no bullet in its place
      expect(marks[0]).toHaveTextContent(new RegExp(`^${ch}$`, 'u'))
      expect(editor.view.contentDOM).not.toHaveTextContent('\u2022')
      expect(editor.getValue()).toBe(`abc${ch}(1)`)
    },
  )

  test('a non-breaking hyphen keeps its glyph with a \u00b0 over it, and the document keeps it', () => {
    const editor = mount('e\u2011mail')
    const mark = editor.view.contentDOM.querySelector('.special-char-nb-hyphen')
    expect(mark).toHaveClass('special-char-mark-glyph')
    expect(mark).toHaveAttribute('aria-label', 'Non-breaking hyphen (U+2011)')
    expect(
      mark.querySelector(':scope > .special-char-mark-label'),
    ).toHaveAttribute('data-label', '\u00b0')
    expect(mark.lastChild.nodeValue).toBe('\u2011')
    expect(editor.getValue()).toBe('e\u2011mail')
  })

  test('the en quad and the em quad get the bracket of the typographic spaces', () => {
    const editor = mount('a\u2000b\u2001c')
    const marks = [
      ...editor.view.contentDOM.querySelectorAll(
        '.special-char-typographic-space',
      ),
    ]
    expect(marks.map((el) => el.getAttribute('aria-label'))).toEqual([
      'En quad (U+2000)',
      'Em quad (U+2001)',
    ])
    for (const el of marks) {
      expect(
        el.querySelector(':scope > .special-char-mark-bracket'),
      ).toBeInTheDocument()
    }
    expect(marks.map((el) => el.lastChild.nodeValue)).toEqual([
      '\u2000',
      '\u2001',
    ])
    expect(editor.getValue()).toBe('a\u2000b\u2001c')
  })

  test('a zero-width joiner inside an emoji sequence is not marked, so the emoji stays whole', () => {
    const editor = mount('\u{1F469}\u200d\u{1F4BB} a\u200db')
    const marks = editor.view.contentDOM.querySelectorAll('.special-char-zwj')
    expect(marks).toHaveLength(1)
    expect(editor.view.contentDOM).toHaveTextContent('\u{1F469}\u200d\u{1F4BB}')
  })

  test('the mark of a zero-width joiner follows an edit next to it: an emoji typed after it joins, a removed one splits', () => {
    for (const [value, insert, expected] of [
      ['\u{1F469}\u200dab', '\u{1F4BB}', 0],
      ['\u{1F469}\u200d\u{1F4BB}', 'ab', 1],
    ]) {
      const editor = mount(value)
      editor.view.dispatch({changes: {from: 3, to: 5, insert}})
      expect(
        editor.view.contentDOM.querySelectorAll('.special-char-zwj'),
      ).toHaveLength(expected)
    }
  })
})

describe('line breaks (display only)', () => {
  const lineBreaks = (editor) =>
    [...editor.view.contentDOM.querySelectorAll('.cm-line')].map(
      (line) => line.querySelectorAll('.special-char-mark-line-break').length,
    )

  test('every line that ends with a line break shows the cattool line feed mark, the last line none', () => {
    const editor = mount('one##$_0A$##two##$_0A$####$_0A$##four')
    expect(lineBreaks(editor)).toEqual([1, 1, 1, 0])
    const mark = editor.view.contentDOM.querySelector(
      '.special-char-mark-line-break',
    )
    expect(mark).toHaveAttribute('aria-label', LINE_BREAK.title)
    expect(mark).not.toHaveAttribute('title')
    expect(
      mark.querySelector(':scope > .special-char-mark-label').dataset.label,
    ).toBe(LINE_BREAK.label)
    // the mark is after the text of its line and holds no text of its own
    const text = mark.parentElement.firstChild
    expect(text.nodeValue).toBe('one')
    expect(
      text.compareDocumentPosition(mark) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
    expect(mark.querySelector('.special-char-mark-label')).toBeEmptyDOMElement()
    expect(editor.getValue()).toBe('one##$_0A$##two##$_0A$####$_0A$##four')
  })

  test('a segment with no line break shows none, a typed line break gets one and loses it on undo', () => {
    const editor = mount('one two')
    expect(lineBreaks(editor)).toEqual([0])
    editor.view.dispatch({changes: {from: 3, to: 4, insert: '\n'}})
    expect(lineBreaks(editor)).toEqual([1, 0])
    expect(editor.getValue()).toBe('one##$_0A$##two')
    editor.view.dispatch({changes: {from: 3, to: 4, insert: ' '}})
    expect(lineBreaks(editor)).toEqual([0])
  })

  test('the mark adds no document position: the end of a line is right before its line break', () => {
    const editor = mount('ab##$_0A$##cd')
    const {view} = editor
    expect(view.state.doc.length).toBe(5)
    expect(view.state.doc.line(1).to).toBe(2)
    expect(view.state.doc.line(2).from).toBe(3)
  })

  test('a carriage return stays its tag chip and gets no line break mark', () => {
    const editor = mount('a##$_0D$##b')
    expect(
      editor.view.contentDOM.querySelector('.special-char-mark-line-break'),
    ).toBeNull()
    expect(editor.getValue()).toBe('a##$_0D$##b')
  })

  test('the carriage return chip shows the boxed CR mark with its tooltip, and stays a tag', () => {
    const editor = mount('a##$_0D$##b')
    const chip = editor.view.contentDOM.querySelector('.tag-cr')
    expect(chip).toHaveAttribute('data-tag-name', 'carriageReturn')
    const mark = chip.querySelector(':scope > .special-char-mark-separator')
    expect(mark).toHaveAttribute('aria-label', 'Carriage return')
    expect(
      mark.querySelector(':scope > .special-char-mark-label'),
    ).toHaveAttribute('data-label', 'CR')
    // the drawing adds no text to the chip
    expect(mark).toHaveTextContent('')
    expect(editor.getValue()).toBe('a##$_0D$##b')
  })
})

describe('spaces (the show whitespace option, display only)', () => {
  const spaceMarks = (editor) => [
    ...editor.view.contentDOM.querySelectorAll('.special-char-space'),
  ]

  test('are marked only with the option, one mark per space, and the document keeps them', () => {
    expect(spaceMarks(mount('a  b'))).toHaveLength(0)

    const editor = mount('a  b', {showWhitespace: true})
    const marks = spaceMarks(editor)
    // a run of spaces is one mark per space, not one element for the run
    expect(marks).toHaveLength(2)
    expect(marks[0].lastChild.nodeValue).toBe(' ')
    expect(
      marks[0].querySelector(':scope > .special-char-mark-label').dataset.label,
    ).toBe('·')
    // no tooltip on every space of the text
    expect(marks[0]).not.toHaveAttribute('aria-label')
    expect(editor.getValue()).toBe('a  b')
  })

  test('the option turns on and off in a live editor, and stays across a new value', () => {
    const editor = mount('a b')
    editor.setShowWhitespace(true)
    expect(spaceMarks(editor)).toHaveLength(1)
    editor.setValue('c d e', {undoable: false})
    expect(spaceMarks(editor)).toHaveLength(2)
    editor.setShowWhitespace(false)
    expect(spaceMarks(editor)).toHaveLength(0)
    // the other marks stay
    editor.setValue('a##$_A0$##b', {undoable: false})
    expect(
      editor.view.contentDOM.querySelectorAll('.special-char-nbsp'),
    ).toHaveLength(1)
    expect(editor.getValue()).toBe('a##$_A0$##b')
  })
})

describe('special characters inside a search hit', () => {
  const search = (editor, ranges) =>
    editor.view.dispatch({
      effects: setLayer.of({
        name: SEARCH_LAYER,
        ranges: ranges.map(([from, to, className = 'searchMarker']) => ({
          from,
          to,
          className,
          tagName: 'mark',
        })),
      }),
    })
  const hits = (editor) =>
    [
      ...editor.view.contentDOM.querySelectorAll(
        `[data-layer=${SEARCH_LAYER}]`,
      ),
    ].map((hit) => [hit.className, hit.textContent])

  test.each([
    ['narrow no-break space', '\u202f', 'special-char-narrow-nbsp'],
    ['zero-width space', '\u200b', 'special-char-zwsp'],
    ['right-to-left mark', '\u200f', 'special-char-rlm'],
    ['tab', '##$_09$##', 'special-char-mark-tab'],
  ])('a %s in a hit keeps its mark, inside the hit', (_, ch, className) => {
    const editor = mount(`a${ch}b`)
    search(editor, [[1, 2, 'searchMarker currSearchItem']])
    const hit = editor.view.contentDOM.querySelector(
      `[data-layer=${SEARCH_LAYER}]`,
    )
    expect(hit.tagName).toBe('MARK')
    expect(hit).toHaveClass('searchMarker', 'currSearchItem')
    expect(hit.querySelector('.cm-specialChar')).toHaveClass(className)
    // the hit is drawn, the text is not changed
    expect(editor.getValue()).toBe(`a${ch}b`)
  })

  test('a hit over text and a special character marks both, each in its own hit element', () => {
    const editor = mount('a\u202fb xy')
    search(editor, [
      [0, 3],
      [4, 6],
    ])
    expect(hits(editor)).toEqual([
      ['searchMarker', 'a'],
      ['searchMarker', '\u202f'],
      ['searchMarker', 'b'],
      ['searchMarker', 'xy'],
    ])
  })

  test('a hit that becomes the current one is drawn again with its new class; an unchanged hit is kept as it is', () => {
    const editor = mount('a\u202fb c\u2009d')
    search(editor, [
      [1, 2],
      [5, 6],
    ])
    const [first, second] = editor.view.contentDOM.querySelectorAll(
      `[data-layer=${SEARCH_LAYER}]`,
    )
    search(editor, [
      [1, 2, 'searchMarker currSearchItem'],
      [5, 6],
    ])
    const [firstAgain, secondAgain] = editor.view.contentDOM.querySelectorAll(
      `[data-layer=${SEARCH_LAYER}]`,
    )
    expect(firstAgain).toHaveClass('currSearchItem')
    expect(firstAgain).not.toBe(first)
    expect(secondAgain).toBe(second)
    expect(secondAgain).not.toHaveClass('currSearchItem')
  })

  test('a hit moved onto another special character is drawn as that character', () => {
    const editor = mount('a\u202fb\u2009c')
    search(editor, [[1, 2]])
    search(editor, [[3, 4]])
    const hit = editor.view.contentDOM.querySelector(
      `[data-layer=${SEARCH_LAYER}]`,
    )
    expect(hit.querySelector('.cm-specialChar')).toHaveAttribute(
      'aria-label',
      expect.stringContaining('U+2009'),
    )
  })

  test('the editor handles a click on a searched mark, as on any mark', () => {
    const editor = mount('a\u202fb')
    search(editor, [[1, 2]])
    const hit = editor.view.contentDOM.querySelector(
      `[data-layer=${SEARCH_LAYER}]`,
    )
    const mark = hit.querySelector('.cm-specialChar')
    // CodeMirror leaves to the browser the events a widget ignores; this one it handles
    const event = new MouseEvent('mousedown', {bubbles: true, cancelable: true})
    mark.dispatchEvent(event)
    expect(event.defaultPrevented).toBe(true)
  })

  test('a lone zero-width joiner in a hit is drawn inside it, the joiner of an emoji is not marked', () => {
    const emoji = '\u{1F469}\u200d\u{1F4BB}'
    const editor = mount(`a\u200db ${emoji}`)
    const joinerInEmoji = 4 + emoji.indexOf('\u200d')
    search(editor, [
      [1, 2],
      [joinerInEmoji, joinerInEmoji + 1],
    ])
    const hits = editor.view.contentDOM.querySelectorAll(
      `[data-layer=${SEARCH_LAYER}]`,
    )
    expect(hits[0].querySelector('.cm-specialChar')).toHaveAttribute(
      'aria-label',
      expect.stringContaining('U+200D'),
    )
    expect(
      [...hits].filter((hit) => hit.querySelector('.cm-specialChar')),
    ).toHaveLength(1)
  })

  test('a special character right after a hit stays out of it', () => {
    const editor = mount('ab\u202fc')
    search(editor, [[0, 2]])
    expect(hits(editor)).toEqual([['searchMarker', 'ab']])
  })

  test('with no search, a special character is its plain mark', () => {
    const editor = mount('a\u202fb')
    search(editor, [[1, 2]])
    search(editor, [])
    expect(hits(editor)).toEqual([])
    expect(
      editor.view.contentDOM.querySelector('.special-char-narrow-nbsp'),
    ).toBeInTheDocument()
  })

  test('a space is drawn in its hit only while spaces are shown', () => {
    const editor = mount('a b')
    search(editor, [[1, 2]])
    expect(
      editor.view.contentDOM.querySelector(`mark .special-char-space`),
    ).not.toBeInTheDocument()
    editor.setShowWhitespace(true)
    expect(
      editor.view.contentDOM.querySelector(`mark .special-char-space`),
    ).toBeInTheDocument()
  })
})
