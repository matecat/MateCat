// The open segment's translation as the cattool search numbers its hits: SegmentStore's decodedTranslation, which the
// editor writes there (SearchUtils.createSearchObject), so a hit counted there is the one replaced here.
import SearchUtils from '../../header/cattol/search/searchUtils'
import {serialize, serializeWithOffsets, tagList} from '../core/docModel'

/** The searched text of each tag of the document, by its document position. */
export const searchedTagTexts = (state) => {
  const {raw, tagAt} = serializeWithOffsets(state)
  const texts = SearchUtils.getSearchedTagTexts(raw)
  return new Map(
    tagAt.map((tag) => [
      tag.from,
      texts.get(tag.raw) ?? state.sliceDoc(tag.from, tag.to),
    ]),
  )
}

/**
 * The document positions of the spaces shown as the space placeholder, classified in the whole segment as the store
 * does: the document is cut in pieces, a character of text or a tag each, as segment strings.
 */
const searchedSpaces = (state) => {
  const pieces = []
  let at = 0
  const addText = (to) => {
    for (; at < to; at++) pieces.push({from: at, to: at + 1, text: true})
  }
  for (const tag of tagList(state)) {
    addText(tag.from)
    pieces.push(tag)
    at = tag.to
  }
  addText(state.doc.length)
  const found = SearchUtils.getSearchedSpaces(
    pieces.map(({from, to}) => serialize(state, from, to)),
  )
  return new Set(
    [...found].filter((i) => pieces[i].text).map((i) => pieces[i].from),
  )
}

/**
 * The searched text of the document and, per character, its document position: null for those of a tag
 * (replaceOccurrenceSpec's `searched`).
 * @returns {{text: string, pos: Array<number|null>}}
 */
export const searchedText = (state) => {
  const tagTexts = searchedTagTexts(state)
  const spaces = searchedSpaces(state)
  let text = ''
  const pos = []
  let at = 0
  const take = (to) => {
    const spacesHere = new Set(
      [...spaces].filter((p) => p >= at && p < to).map((p) => p - at),
    )
    SearchUtils.getSearchedChars(state.sliceDoc(at, to), spacesHere).forEach(
      (char, i) => {
        text += char
        for (let k = 0; k < char.length; k++) pos.push(at + i)
      },
    )
  }
  for (const tag of tagList(state)) {
    take(tag.from)
    const tagText = tagTexts.get(tag.from)
    text += tagText
    for (let k = 0; k < tagText.length; k++) pos.push(null)
    at = tag.to
  }
  take(state.doc.length)
  return {text, pos}
}
