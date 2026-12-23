// Display-only marks for characters the translator cannot otherwise see. Nothing here changes the document.
import {
  Compartment,
  Facet,
  RangeSetBuilder,
  StateField,
} from '@codemirror/state'
import {
  Decoration,
  EditorView,
  WidgetType,
  highlightSpecialChars,
} from '@codemirror/view'
import {
  LINE_BREAK,
  LONE_ZWJ_PATTERN,
  TAB,
  specialCharMark,
  specialCharsPattern,
} from '../../../utils/segmentText/specialChars'
import {placeMarkTooltipOnHover} from '../../../utils/segmentText/markTooltip'
import {LAYER_ATTRIBUTE, SEARCH_LAYER, layers} from './layers'

// The marks are drawn by the editor, never by a glyph of the font: a font with no glyph for the character (LSEP in
// Chrome on macOS) would show nothing. The table and the classes are shared with SegmentView
// (utils/segmentText/specialChars.js), and so are the styles (css/sass/components/segment/SpecialCharMarks.scss).

// A visual part of a mark: drawn by its own `::before` (a label) or its border (a shape), so it holds no text that a
// selection, a copy or a screen reader could pick up.
const part = (className, label) => {
  const el = document.createElement('span')
  el.className = className
  el.setAttribute('aria-hidden', 'true')
  if (label) el.dataset.label = label
  return el
}

/**
 * The element of `mark` (utils/segmentText/specialChars.js) for the character `ch`, with `className` before the
 * classes of the mark.
 */
export const renderMark = (mark, ch, className = '') => {
  const el = document.createElement('span')
  el.className = className ? `${className} ${mark.className}` : mark.className
  if (mark.title) el.setAttribute('aria-label', mark.title)
  if (mark.label) el.append(part('special-char-mark-label', mark.label))
  if (mark.shape) el.append(part(`special-char-mark-${mark.shape}`))
  // a mark that keeps its width holds the character, after its drawing (Firefox does not wrap the line after a space
  // that an absolutely positioned element follows); any other mark replaces it
  if (mark.keepsWidth) el.append(ch)
  return el
}

const renderSpecial = (showWhitespace) => (code, description, placeholder) => {
  const ch = String.fromCodePoint(code)
  const mark = specialCharMark(ch, {showWhitespace})
  if (mark) return renderMark(mark, ch, 'cm-specialChar')
  // the other bidi and control characters: CodeMirror's own mark
  const el = document.createElement('span')
  el.className = 'cm-specialChar'
  el.textContent = placeholder
  el.setAttribute('aria-label', description)
  return el
}

// The marked characters: the table and the tab always, the space with `showWhitespace`. A space mark is a replace
// widget like the others (it holds the space, so the line still wraps there): a mark decoration would join a run of
// spaces into one element, with one dot for all of them.
const specialChars = (showWhitespace) =>
  highlightSpecialChars({
    addSpecialChars: new RegExp(
      specialCharsPattern({showWhitespace, zeroWidthJoiner: false}),
      'u',
    ),
    render: renderSpecial(showWhitespace),
  })

// The zero-width joiner is marked here, not by highlightSpecialChars: whether it is marked depends on the characters
// around it (none inside an emoji sequence), and that plugin looks again only at the characters an edit changed.
class ZeroWidthJoinerWidget extends WidgetType {
  eq() {
    return true
  }
  toDOM() {
    return renderSpecial(false)(0x200d)
  }
  ignoreEvent() {
    return false
  }
}

const zeroWidthJoinerMark = Decoration.replace({
  widget: new ZeroWidthJoinerWidget(),
})

const zeroWidthJoinerMarks = (doc) => {
  const builder = new RangeSetBuilder()
  for (const {index} of doc
    .toString()
    .matchAll(new RegExp(LONE_ZWJ_PATTERN, 'gu'))) {
    builder.add(index, index + 1, zeroWidthJoinerMark)
  }
  return builder.finish()
}

// Every mark again on each edit, as for the line breaks: an edit next to a joiner can change whether it is marked.
const zeroWidthJoiners = StateField.define({
  create: (state) => zeroWidthJoinerMarks(state.doc),
  update: (marks, tr) =>
    tr.docChanged ? zeroWidthJoinerMarks(tr.state.doc) : marks,
  provide: (field) => EditorView.decorations.from(field),
})

class LineBreakWidget extends WidgetType {
  eq() {
    return true
  }
  toDOM() {
    const el = document.createElement('span')
    el.className = LINE_BREAK.className
    el.setAttribute('aria-label', LINE_BREAK.title)
    el.append(part('special-char-mark-label', LINE_BREAK.label))
    return el
  }
  // a click on the mark places the caret like a click at the end of the line
  ignoreEvent() {
    return false
  }
}

const lineBreakMark = Decoration.widget({
  widget: new LineBreakWidget(),
  side: 1,
})

// At the end of every line but the last: each one ends with a "\n". Segments are short, the whole document is cheap.
const lineBreakMarks = (doc) => {
  const builder = new RangeSetBuilder()
  for (let n = 1; n < doc.lines; n++) {
    const {to} = doc.line(n)
    builder.add(to, to, lineBreakMark)
  }
  return builder.finish()
}

const lineBreaks = StateField.define({
  create: (state) => lineBreakMarks(state.doc),
  update: (marks, tr) => (tr.docChanged ? lineBreakMarks(tr.state.doc) : marks),
  provide: (field) => EditorView.decorations.from(field),
})

// The tab is CodeMirror's own widget (it sizes it to the next tab stop): only its arrow is drawn here, with the label
// and the color of the shared tab mark.
const displayTheme = EditorView.baseTheme({
  // the character a mark holds (a space, a hyphen, a bidi mark) keeps the color of the text, not CodeMirror's red
  '.cm-specialChar.special-char-mark': {color: 'inherit'},
  '.cm-tab': {position: 'relative'},
  '.cm-tab::before': {
    content: JSON.stringify(TAB.label),
    position: 'absolute',
    left: '0',
    color: 'var(--color-blue-500, #0099cc)',
  },
})

// The tooltip of a mark stays inside the segment list, which clips it (utils/segmentText/markTooltip.js).
const markTooltips = EditorView.domEventHandlers({
  mouseover: (event) => {
    placeMarkTooltipOnHover(event)
    return false
  },
})

// The show whitespace option can change while the editor lives (the user's setting): it sits in a compartment.
const whitespaceCompartment = new Compartment()

// Whether spaces are marked, as the compartment holding the special characters was last configured.
const showWhitespaceFacet = Facet.define({
  combine: (values) => values.includes(true),
})

const specialCharsDisplay = (showWhitespace) => [
  specialChars(showWhitespace),
  showWhitespaceFacet.of(showWhitespace),
]

// A special character inside a search hit, drawn as its mark inside a hit element of its own: CodeMirror does not wrap
// the drawing of a character in the mark of a layer.
class SearchedSpecialCharWidget extends WidgetType {
  constructor(ch, mark, className) {
    super()
    this.ch = ch
    this.mark = mark
    this.className = className
  }
  eq(other) {
    return other.ch === this.ch && other.className === this.className
  }
  toDOM() {
    // the hit around the mark, as a hit on text is: the mark keeps its own background (a zero-width bar is one)
    const hit = document.createElement('mark')
    hit.className = this.className
    hit.setAttribute(LAYER_ATTRIBUTE, SEARCH_LAYER)
    hit.append(renderMark(this.mark, this.ch, 'cm-specialChar'))
    return hit
  }
  ignoreEvent() {
    return false
  }
}

const searchedSpecialChars = EditorView.decorations.compute(
  [layers, showWhitespaceFacet],
  (state) => {
    const search = state.field(layers).get(SEARCH_LAYER)
    if (!search?.set.size) return Decoration.none
    const showWhitespace = state.facet(showWhitespaceFacet)
    const hits = []
    search.set.between(0, state.doc.length, (from, to, deco) => {
      hits.push({from, to, className: deco.spec.class})
    })
    // the characters are found in the whole text: a joiner inside an emoji is no lone joiner, even at the edge of a hit
    const pattern = new RegExp(specialCharsPattern({showWhitespace}), 'gu')
    const builder = new RangeSetBuilder()
    for (const {0: ch, index: at} of state.doc.toString().matchAll(pattern)) {
      const hit = hits.find(({from, to}) => from <= at && at < to)
      if (!hit) continue
      builder.add(
        at,
        at + ch.length,
        Decoration.replace({
          widget: new SearchedSpecialCharWidget(
            ch,
            specialCharMark(ch, {showWhitespace}),
            hit.className,
          ),
        }),
      )
    }
    return builder.finish()
  },
)

/** The effect that turns the space marks on or off in a live editor. */
export const setShowWhitespaceEffect = (showWhitespace) =>
  whitespaceCompartment.reconfigure(specialCharsDisplay(showWhitespace))

/**
 * The characters of `SPECIAL_CHARS` and the tab are always marked (nbsp, tab and word joiner are what the cattool
 * shows as the `°`, tab-arrow and word joiner tags), and so is every line break (the cattool line feed glyph);
 * spaces only when `showWhitespace` is on.
 */
export const displayExtensions = ({showWhitespace = false} = {}) => [
  // before the special characters: of higher precedence, the drawing of a searched one replaces theirs
  searchedSpecialChars,
  whitespaceCompartment.of(specialCharsDisplay(showWhitespace)),
  zeroWidthJoiners,
  lineBreaks,
  displayTheme,
  markTooltips,
]
