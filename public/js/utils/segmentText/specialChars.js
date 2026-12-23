// Display-only marks for characters a translator cannot otherwise see: the one table shared by the segment editor
// (editor/core/display.js) and the read-only SegmentView, so a segment looks the same open and closed. Nothing here
// changes the text. The styles are in css/sass/components/segment/SpecialCharMarks.scss.
//
// A mark is a span with an `aria-label` (its tooltip: the cattool tooltip, commons/_aria-label-tooltip.scss, owns
// `::before`/`::after` of every element that has one) whose visual parts are child elements that hold no text:
// `special-char-mark-label` draws `label` with its own `::before`, `special-char-mark-<shape>` draws an outline.
// `keepsWidth`: the mark holds the character itself, so it takes its real width and draws over it (a bidi mark holds
// it for its effect on the order of the text around it); every other mark stands for a character that has no width of
// its own (or that would break the line).

// `widen`: the room a narrow space gets on both sides (`small`, `medium`, `large`), so its mark is about 0.4em wide.
const space = (
  title,
  className,
  {label = '', shape = '', widen = ''} = {},
) => ({
  label,
  shape,
  className: `special-char-mark special-char-mark-space ${className}${widen ? ` special-char-space-widen-${widen}` : ''}`,
  title,
  keepsWidth: true,
})
const zeroWidth = (title, className) => ({
  label: '',
  shape: '',
  className: `special-char-mark special-char-mark-zero-width ${className}`,
  title,
  keepsWidth: false,
})
// A glyph of the font that looks like another one (the non-breaking hyphen): its label is drawn over it.
const glyph = (title, className, label) => ({
  label,
  shape: '',
  className: `special-char-mark special-char-mark-glyph ${className}`,
  title,
  keepsWidth: true,
})
// A bidi mark (left-to-right, right-to-left, Arabic letter): a bar with the arrow of its direction, its `label`. The
// mark holds the character, so the text around it is still ordered as the character says.
const bidiMark = (title, className, label) => ({
  label,
  shape: '',
  className: `special-char-mark special-char-mark-bidi ${className}`,
  title,
  keepsWidth: true,
})
const separator = (title, label) => ({
  label,
  shape: '',
  className: 'special-char-mark special-char-mark-separator',
  title,
  keepsWidth: false,
})

/**
 * Every special character that is always marked, character -> {label, shape, className, title, keepsWidth}. `label`
 * is the text the mark shows (none for a bar or an underline), `shape` the outline drawn over a space (`bracket`,
 * `box`), `title` its tooltip. The tab, the line break and the space are `TAB`, `LINE_BREAK` and `SPACE`.
 */
export const SPECIAL_CHARS = {
  ' ': space('Non-breaking space (U+00A0)', 'special-char-nbsp', {
    label: '°', // the nbsp tag placeholder of the cattool
  }),
  ' ': space('Narrow non-breaking space (U+202F)', 'special-char-narrow-nbsp', {
    label: '°',
    shape: 'bracket',
    widen: 'medium',
  }),
  ' ': space('En space (U+2002)', 'special-char-typographic-space', {
    shape: 'bracket',
  }),
  ' ': space('Em space (U+2003)', 'special-char-typographic-space', {
    shape: 'bracket',
  }),
  '\u2000': space('En quad (U+2000)', 'special-char-typographic-space', {
    shape: 'bracket',
  }),
  '\u2001': space('Em quad (U+2001)', 'special-char-typographic-space', {
    shape: 'bracket',
  }),
  ' ': space('Three-per-em space (U+2004)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'small',
  }),
  ' ': space('Four-per-em space (U+2005)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'small',
  }),
  ' ': space('Six-per-em space (U+2006)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'medium',
  }),
  ' ': space('Figure space (U+2007)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'medium',
  }),
  ' ': space('Punctuation space (U+2008)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'large',
  }),
  ' ': space('Thin space (U+2009)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'medium',
  }),
  ' ': space('Hair space (U+200A)', 'special-char-typographic-space', {
    shape: 'bracket',
    widen: 'large',
  }),
  ' ': space(
    'Medium mathematical space (U+205F)',
    'special-char-typographic-space',
    {shape: 'bracket', widen: 'small'},
  ),
  '　': space('Ideographic space (U+3000)', 'special-char-ideographic-space', {
    shape: 'box',
  }),
  '⁠': zeroWidth('Word joiner (U+2060)', 'special-char-word-joiner'), // the cattool word joiner tag: a blue bar
  '﻿': zeroWidth('Zero-width non-breaking space (U+FEFF)', 'special-char-bom'),
  '​': zeroWidth('Zero-width space (U+200B)', 'special-char-zwsp'),
  '‌': zeroWidth('Zero-width non-joiner (U+200C)', 'special-char-zwnj'),
  '‍': zeroWidth('Zero-width joiner (U+200D)', 'special-char-zwj'),
  '­': zeroWidth('Soft hyphen (U+00AD)', 'special-char-soft-hyphen'),
  '\u2011': glyph(
    'Non-breaking hyphen (U+2011)',
    'special-char-nb-hyphen',
    '°',
  ),
  '\u200e': bidiMark('Left-to-right mark (U+200E)', 'special-char-lrm', '→'),
  '\u200f': bidiMark('Right-to-left mark (U+200F)', 'special-char-rlm', '←'),
  '\u061c': bidiMark('Arabic letter mark (U+061C)', 'special-char-alm', '⇠'),
  ' ': separator('Line separator (U+2028)', 'LS'),
  ' ': separator('Paragraph separator (U+2029)', 'PS'),
}

/**
 * An ordinary space, marked only with the user's show whitespace option. No tooltip: one on every space of the text
 * would get in the way of reading it.
 */
const SPACE = space(null, 'special-char-space', {label: '·'})

/** The tab ("\t", the cattool tab tag): its arrow at the start of the tab's width. */
export const TAB = {
  label: '⇥',
  shape: '',
  className: 'special-char-mark special-char-mark-tab',
  title: 'Tab (U+0009)',
  keepsWidth: true,
}

/** The end-of-line mark of a line break ("\n", the cattool line feed tag): the glyph of the cattool `tag-lf` chip. */
export const LINE_BREAK = {
  label: '↵',
  shape: '',
  className: 'special-char-mark special-char-mark-line-break',
  title: 'Line break',
  keepsWidth: false,
}

/**
 * The carriage return (the cattool carriage return tag): the editor keeps it a tag, and its chip shows this mark in
 * place of a label.
 */
export const CARRIAGE_RETURN = separator('Carriage return', 'CR')

/**
 * The tags of a segment string that stand for one character, which the editor holds as that character and both
 * views show as its mark, never as a tag chip. The carriage return is not one: the editor keeps it a tag.
 */
export const CHARACTER_TAGS = {
  lineFeed: '\n',
  nbsp: ' ',
  tab: '\t',
  wordJoiner: '⁠',
}

/** The mark of `ch`, or null when it has none. The space has one only with `showWhitespace`. */
export const specialCharMark = (ch, {showWhitespace = false} = {}) => {
  if (ch === '\n') return LINE_BREAK
  if (ch === '\t') return TAB
  if (ch === ' ') return showWhitespace ? SPACE : null
  return SPECIAL_CHARS[ch] ?? null
}

const escape = (ch) => `\\u${ch.charCodeAt(0).toString(16).padStart(4, '0')}`

// The zero-width joiner between two pictographs (a skin tone or variation selector may follow the first) joins
// them into one emoji, as in the woman technologist: a mark there would split it. Anywhere else it is marked.
const ZWJ = '\u200d'
/** A regular expression (as source, for the `u` flag) that matches the zero-width joiner of no emoji sequence. */
export const LONE_ZWJ_PATTERN = `(?<!\\p{Extended_Pictographic}[\\p{Emoji_Modifier}\\ufe0f]*)${escape(ZWJ)}|${escape(ZWJ)}(?!\\p{Extended_Pictographic})`

/**
 * A regular expression (as source, for the `u` flag) that matches every character `specialCharMark` marks with the
 * same `showWhitespace`, except the zero-width joiner of an emoji sequence. With `zeroWidthJoiner` off it matches no
 * zero-width joiner at all.
 */
export const specialCharsPattern = ({
  showWhitespace = false,
  zeroWidthJoiner = true,
} = {}) =>
  `(?:[${[
    '\t',
    '\n',
    ...Object.keys(SPECIAL_CHARS).filter((ch) => ch !== ZWJ),
    ...(showWhitespace ? [' '] : []),
  ]
    .map(escape)
    .join('')}]${zeroWidthJoiner ? `|${LONE_ZWJ_PATTERN}` : ''})`
