import {createSegmentState} from '../core/createSegmentEditor'
import {serialize} from '../core/docModel'
import {searchedText} from './searchedText'
import {translationUpdate} from '../../segments/targetEditorBridge'
import {setTagSignatureMiddleware} from '../../segments/utils/DraftMatecatUtils/tagModel'
import corpus from '../core/__fixtures__/roundTripCorpus.json'

let showWhitespace = false
setTagSignatureMiddleware('space', () => showWhitespace)
afterAll(() => setTagSignatureMiddleware('space', () => false))

const segments = [
  ...corpus.map(({segment}) => segment),
  'a##$_0D$##b##$_0D$####$_0A$##c',
  'x\u200By \u{1F600} z',
  // Spaces the store classifies in the whole segment: a bracket of the text on the other side of a line break
  'a b##$_0D$##&gt; a b',
  'a b##$_0D$####$_0A$##&gt; a b',
  'a b##$_0A$##&gt; a b',
  'a &lt;b##$_0D$##c d',
  'a &lt;b ##$_0D$## c&gt; d',
  'a ##$_0D$## b',
  'a <x id="1"/> b##$_0D$##&gt; c',
]

describe.each([false, true])('with whitespace shown: %s', (shown) => {
  beforeAll(() => {
    showWhitespace = shown
  })

  test.each(segments)(
    'is the decodedTranslation the editor puts in the store: %s',
    (segment) => {
      const state = createSegmentState(segment, {mode: 'target'})
      const {text, pos} = searchedText(state)
      expect(text).toBe(translationUpdate(serialize(state)).plainText)
      expect(pos).toHaveLength(text.length)
    },
  )
})

test('each character of the text points at its document position, a tag at none', () => {
  // doc: "a<x id="1"/>b", an nbsp, "c"; searched: "a1b", the nbsp placeholder, "c"
  const state = createSegmentState('a<x id="1"/>b##$_A0$##c', {mode: 'target'})
  expect(searchedText(state)).toEqual({
    text: 'a1b°c',
    pos: [0, null, 12, 13, 14],
  })
})
