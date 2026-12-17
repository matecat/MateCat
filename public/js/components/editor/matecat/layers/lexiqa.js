// Lexiqa warnings on the source and the target (activateLexiqa). Lexiqa checks the "Lexiqa text" of the segment (prepareTextForLexiqa:
// text decoded, each tag written as `<label>`, whitespace tags as their `lexiqaText`), so its offsets are aligned back
// to the document here: a document character is itself, or what its whitespace tag is written as, and every other tag
// spans the `<label>` the Lexiqa text writes for it.
import {Base64} from 'js-base64'
import {cloneDeep} from 'lodash'
import LexiqaUtils from '../../../../utils/lxq.main'
import {getGEquivText} from '../../../../utils/segmentText/compressibleTagUtils'
import {
  getNoLexiqaTag,
  tagSignatures,
} from '../../../../utils/segmentText/tagModel'
import {CR} from '../../core/docModel'
import {chipTokens} from '../../core/tags'

export const LEXIQA_CLASS = 'lexiqahighlight'

// The whitespace tags the document holds as characters. A space is one only while visible spaces are on.
const TAG_FOR_CHAR = {' ': 'nbsp', '\t': 'tab', '\n': 'lineFeed', ' ': 'space'}

/** How the Lexiqa text writes a document character (transformTagsToLexiqaText). */
export const lexiqaChar = (ch) => {
  const signature = tagSignatures[TAG_FOR_CHAR[ch]]
  if (!signature?.replaceForLexiqa) return ch
  return signature.convertToLexiqaIgnoreAnglesBrackets
    ? signature.lexiqaText
    : `<${signature.lexiqaText}>`
}

// unescapeHTMLRecursive: entities decoded until none is left.
const ENTITY_RE = /&amp;|&lt;|&gt;|&nbsp;|&apos;|&quot;/
const unescapeEntities = (text) => {
  while (ENTITY_RE.test(text)) {
    text = text
      .replace(/&lt;/g, '<')
      .replace(/&gt;/g, '>')
      .replace(/&amp;amp;/g, '&')
      .replace(/&amp;/g, '&')
      .replace(/&nbsp;/g, ' ')
      .replace(/&apos;/g, "'")
      .replace(/&quot;/g, '"')
  }
  return text
}

/**
 * The label the Lexiqa text writes between the brackets of a tag that is not a closing one (transformTagsToLexiqaText
 * over decodeTagInfo), or null when it writes none: the decoded equiv-text of a ph, the equiv-text or id of a g, the
 * id of any other tag, else its placeholder.
 */
export const lexiqaLabel = (markup, name) => {
  const signature = tagSignatures[name]
  if (!signature) return null
  const {placeholderRegex, decodeNeeded, placeholder} = signature
  if (signature.replaceForLexiqa) {
    return signature.convertToLexiqaIgnoreAnglesBrackets
      ? null
      : signature.lexiqaText
  }
  const id = /id="(-?\w+)"/.exec(markup)?.[1] ?? ''
  const captured = placeholderRegex?.exec(markup)?.[1]
  let content = placeholder ?? ''
  if (captured !== undefined) {
    content = unescapeEntities(
      decodeNeeded ? Base64.decode(captured).replace(/[\n\r]/g, '') : captured,
    ).replace(/\n/g, ' ')
  }
  const equivText = name === 'g' && getGEquivText(markup)
  if (equivText) content = unescapeEntities(equivText).replace(/\r\n?|\n/g, ' ')
  return decodeNeeded || name === 'g' || id === '' ? content : id
}

/**
 * The label of each tag of `tags` in the Lexiqa text (lexiqaLabel); a closing tag has the one of the opening tag it
 * closes, `?` when none is open (matchTag).
 * @returns {Array<string|null>}
 */
const lexiqaLabels = (state, tags) => {
  const open = []
  return tags.map(({from, to, token}) => {
    const signature = tagSignatures[token.name]
    if (signature?.isClosure) return open.length ? open.pop() : '?'
    const label = lexiqaLabel(state.sliceDoc(from, to), token.name)
    if (signature && !signature.selfClosing) open.push(label)
    return label
  })
}

const fitsAt = (text, needle, at, isLast) =>
  text.startsWith(needle, at) && (!isLast || at + needle.length === text.length)

/**
 * Document position of every character of `lexiqaText` (a tag's characters all point at the tag), or null when the
 * two texts cannot be aligned (the Lexiqa text is stale).
 *
 * The document is cut at every tag written as `<label>` into pieces Lexiqa writes as they are (text, whitespace tags,
 * line breaks), and the Lexiqa text is read once from left to right: each piece but the first follows a `>`, each but
 * the last is followed by a `<`. A tag spans the label the Lexiqa text writes for it (lexiqaLabel), so a label that
 * reads like the text around it (`>wrld<`) is not cut short. When the text after that label does not follow (a label
 * written differently), the label is whatever lies before the first place the next piece fits, as in a glob.
 * @returns {number[]|null} length `lexiqaText.length`
 */
export const alignLexiqaText = (state, lexiqaText) => {
  const doc = state.doc.toString()
  const pieces = [{text: '', at: []}]
  const labelled = []
  const tags = chipTokens(state)
  const labels = lexiqaLabels(
    state,
    tags.filter((tag) => tag.token.raw !== CR),
  )
  const write = (written, pos) => {
    const piece = pieces[pieces.length - 1]
    piece.text += written
    for (let i = 0; i < written.length; i++) piece.at.push(pos)
  }
  let pos = 0
  for (const tag of [...tags, null]) {
    // A character outside the BMP is two positions in the document: `pos` steps by character, not by index.
    for (const ch of doc.slice(pos, tag ? tag.from : doc.length)) {
      write(lexiqaChar(ch), pos)
      pos += ch.length
    }
    if (!tag) break
    if (tag.token.raw === CR) {
      write(lexiqaChar('\n'), tag.from) // written as a line break
    } else {
      labelled.push(tag.from)
      pieces.push({text: '', at: []})
    }
    pos = tag.to
  }
  const last = pieces.length - 1
  const map = []
  let j = 0
  for (let i = 0; i <= last; i++) {
    const needle = `${i > 0 ? '>' : ''}${pieces[i].text}${i < last ? '<' : ''}`
    const labelEnd =
      i > 0 && labels[i - 1] !== null ? j + labels[i - 1].length : -1
    let found = lexiqaText.length - needle.length
    if (i === 0) found = 0
    else if (labelEnd >= 0 && fitsAt(lexiqaText, needle, labelEnd, i === last))
      found = labelEnd
    else if (i < last) found = lexiqaText.indexOf(needle, j)
    if (found < j || !lexiqaText.startsWith(needle, found)) return null
    // The tag before the piece spans from its `<` to its `>`.
    while (map.length <= found && i > 0) map.push(labelled[i - 1])
    for (const at of pieces[i].at) map.push(at)
    j = found + needle.length
  }
  return j === lexiqaText.length ? map : null
}

// Draft's canDecorateRange: a warning covering a tag Lexiqa must not check is not shown at all.
const coversNoLexiqaTag = (state, from, to) => {
  const excluded = getNoLexiqaTag()
  return chipTokens(state).some(
    (tag) =>
      tag.from < to && tag.to > from && excluded.includes(tag.token.name),
  )
}

/**
 * Lexiqa warnings (ranges from `LexiqaUtils.getRanges`, offsets in `lexiqaText`) as document ranges. Warnings that
 * cannot be placed are dropped.
 */
export const lexiqaDocRanges = (state, warnings, lexiqaText) => {
  if (!warnings?.length || !lexiqaText) return []
  const map = alignLexiqaText(state, lexiqaText)
  if (!map) return []
  const docEnd = (e) => (e < map.length ? map[e] : state.doc.length)
  return warnings
    .filter(({start, end}) => end > start && start < map.length)
    .map((warning) => ({
      warning,
      from: map[warning.start],
      to: docEnd(warning.end),
    }))
    .filter(({from, to}) => to > from && !coversNoLexiqaTag(state, from, to))
}

/**
 * The Lexiqa layer of the source (`lexiqa.source` over `lxqDecodedSource`) or, with `isSource` false, of the target
 * (`lexiqa.target` over `lxqDecodedTranslation`) of `segment`. Target warnings also carry Lexiqa's suggestions.
 */
export const lexiqaRanges = (state, segment, isSource = true) => {
  const {lexiqa, sid} = segment
  const results = isSource ? lexiqa?.source : lexiqa?.target
  const lexiqaText = isSource
    ? segment.lxqDecodedSource
    : segment.lxqDecodedTranslation
  if (!results || !Object.keys(results).length) return []
  const ranges = LexiqaUtils.getRanges(cloneDeep(results), lexiqaText, isSource)
  return lexiqaDocRanges(state, ranges, lexiqaText).map(
    ({from, to, warning}) => {
      const messages =
        warning.myClass && warning.errorid
          ? LexiqaUtils.buildTooltipMessages(warning, sid, isSource)
          : undefined
      return {
        from,
        to,
        className: LEXIQA_CLASS,
        ...(messages && warning.color
          ? {attributes: {style: `background-color: ${warning.color}`}}
          : {}),
        data: {type: 'lexiqa', messages},
      }
    },
  )
}
