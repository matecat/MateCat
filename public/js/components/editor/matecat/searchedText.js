// The open segment's translation as the cattool search numbers its hits: SegmentStore's decodedTranslation, which the
// editor writes there (SearchUtils.createSearchObject), so a hit counted there is the one replaced here.
import SearchUtils from '../../header/cattol/search/searchUtils'
import {serializeWithOffsets, tagList} from '../core/docModel'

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
 * The searched text of the document and, per character, its document position: null for those of a tag
 * (replaceOccurrenceSpec's `searched`).
 * @returns {{text: string, pos: Array<number|null>}}
 */
export const searchedText = (state) => {
  const tagTexts = searchedTagTexts(state)
  let text = ''
  const pos = []
  let at = 0
  const take = (to) => {
    SearchUtils.getSearchedChars(state.sliceDoc(at, to)).forEach((char, i) => {
      text += char
      for (let k = 0; k < char.length; k++) pos.push(at + i)
    })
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
