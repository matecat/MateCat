// Edits of the text between tags, which leave every tag as it is: a transform of the selected text (the toolbar's
// upper/lower case) and the replace of one search occurrence.
import {tagList} from './docModel'

/** The stretches of from..to that are not tags, as [{from, to}]. */
export const textRuns = (state, from = 0, to = state.doc.length) => {
  const runs = []
  let at = from
  for (const tag of tagList(state, from, to)) {
    if (tag.to <= at || tag.from >= to) continue
    if (tag.from > at) runs.push({from: at, to: tag.from})
    at = tag.to
  }
  if (at < to) runs.push({from: at, to})
  return runs
}

// The text character before `pos`, tags skipped; '' at the start of the document.
const charBefore = (state, pos) => {
  for (const tag of tagList(state, 0, pos).reverse()) {
    if (tag.to === pos) pos = tag.from
  }
  return pos > 0 ? state.sliceDoc(pos - 1, pos) : ''
}

// The text character after `pos`, tags skipped; '' at the end of the document.
const charAfter = (state, pos) => {
  for (const tag of tagList(state, pos)) {
    if (tag.from === pos) pos = tag.to
  }
  return pos < state.doc.length ? state.sliceDoc(pos, pos + 1) : ''
}

/**
 * Transaction spec replacing the text of the selection, run by run between tags, with `fn(text)`; the selection
 * still covers it. Null when the selection is empty.
 *
 * A run after a tag continues the text before the tag (a tag can sit inside a word), so it is transformed together
 * with the character before the tag, which is then dropped: capitalize starts no word there. The selection's own
 * start is a start, as in the Draft editor, even when a tag follows it. Each run is also transformed together with
 * the character after it, then dropped: lower case writes a final sigma only where the word really ends.
 */
export const transformSelectionSpec = (state, fn) => {
  const sel = state.selection.main
  if (sel.empty) return null
  const transform = (from, to, first) => {
    const before = first ? '' : charBefore(state, from)
    const after = charAfter(state, to)
    const text = before + state.sliceDoc(from, to)
    // the end is where the text ends without the character after it: that character alone can change length
    // where it does not in context (capitalize turns a lone ß into SS)
    return fn(text + after).slice(fn(before).length, fn(text).length)
  }
  const changes = state.changes(
    textRuns(state, sel.from, sel.to).map(({from, to}, i) => ({
      from,
      to,
      insert: transform(from, to, i === 0),
    })),
  )
  const map = (pos) => changes.mapPos(pos, pos === sel.from ? -1 : 1)
  return {changes, selection: {anchor: map(sel.anchor), head: map(sel.head)}}
}

// A character no term matches: by default a tag stands for it, so a match never runs across a tag.
const UNMATCHABLE = '\uFFFC'

// The document as it is searched by default: its text, each tag as UNMATCHABLE.
const docText = (state) => {
  let text = ''
  const pos = []
  let at = 0
  for (const run of textRuns(state)) {
    for (; at < run.from; at++) {
      text += UNMATCHABLE
      pos.push(null)
    }
    for (; at < run.to; at++) {
      text += state.sliceDoc(at, at + 1)
      pos.push(at)
    }
  }
  return {text, pos}
}

/**
 * Transaction spec replacing the `index`-th match of `regex` (counted from 0 through the document) with `text`.
 * `searched(state)` is the text the matches are counted in, `{text, pos}`: `pos` holds the document position of each
 * character of `text`, null for those standing for a tag. A match there takes its number but is never replaced, a tag
 * being locked. Null when there is no such match, or when it touches a tag.
 */
export const replaceOccurrenceSpec = (
  state,
  regex,
  index,
  text,
  searched = docText,
) => {
  const global = new RegExp(
    regex.source,
    regex.flags.includes('g') ? regex.flags : regex.flags + 'g',
  )
  const {text: str, pos} = searched(state)
  const match = [...str.matchAll(global)].filter((m) => m[0].length)[index]
  if (!match) return null
  // A match in one stretch of text has consecutive positions; one in a tag, or across one, has not.
  const positions = pos.slice(match.index, match.index + match[0].length)
  const from = positions[0]
  if (from === null || positions.some((p, i) => p !== from + i)) return null
  return {changes: {from, to: from + match[0].length, insert: text}}
}
