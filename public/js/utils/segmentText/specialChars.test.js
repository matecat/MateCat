import {
  CHARACTER_TAGS,
  LINE_BREAK,
  SPECIAL_CHARS,
  TAB,
  specialCharMark,
  specialCharsPattern,
} from './specialChars'
import {tagSignatures} from './tagModel'

// Ordinary text, bidi controls (CodeMirror's own marks in the editor) and the characters of the table.
const CANDIDATES = [
  'a',
  '°',
  ' ',
  '\t',
  '\n',
  '\r',
  '\u202e',
  '⁦',
  ...Object.keys(SPECIAL_CHARS),
]

describe('specialCharMark', () => {
  test('the tab and the line break always have their mark, ordinary text none', () => {
    expect(specialCharMark('\t')).toBe(TAB)
    expect(specialCharMark('\n')).toBe(LINE_BREAK)
    expect(specialCharMark('a')).toBeNull()
    // a bidi control with no mark of its own: the editor leaves it to CodeMirror
    expect(specialCharMark('\u202e')).toBeNull()
    // a typed degree sign is text, not the nbsp mark that shows one
    expect(specialCharMark('°')).toBeNull()
  })

  test('the space has a mark only with showWhitespace, and it has no tooltip', () => {
    expect(specialCharMark(' ')).toBeNull()
    const mark = specialCharMark(' ', {showWhitespace: true})
    expect(mark.className).toContain('special-char-space')
    expect(mark.title).toBeNull()
    expect(mark.keepsWidth).toBe(true)
  })
})

describe('specialCharsPattern', () => {
  test.each([false, true])(
    'matches exactly the characters that have a mark (showWhitespace %s)',
    (showWhitespace) => {
      const regex = new RegExp(
        `^${specialCharsPattern({showWhitespace})}$`,
        'u',
      )
      for (const ch of CANDIDATES) {
        expect([ch, regex.test(ch)]).toEqual([
          ch,
          specialCharMark(ch, {showWhitespace}) !== null,
        ])
      }
    },
  )
})

describe('the zero-width joiner', () => {
  const zwj = (text) =>
    [...text.matchAll(new RegExp(specialCharsPattern(), 'gu'))].filter(
      ([m]) => m === '\u200d',
    ).length

  test('is not marked inside an emoji sequence, which it joins into one emoji', () => {
    expect(zwj('\u{1F469}\u200d\u{1F4BB}')).toBe(0)
    expect(zwj('\u{1F469}\u{1F3FD}\u200d\u{1F4BB}')).toBe(0)
    expect(zwj('\u2764\ufe0f\u200d\u{1F525}')).toBe(0)
  })

  test('is marked anywhere else', () => {
    expect(zwj('a\u200db')).toBe(1)
    expect(zwj('\u{1F469}\u200db')).toBe(1)
    expect(zwj('a\u200d\u{1F4BB}')).toBe(1)
    expect(zwj('\u200d')).toBe(1)
  })
})

describe('CHARACTER_TAGS', () => {
  test('each placeholder tag stands for the character its tag signature names', () => {
    expect(CHARACTER_TAGS.nbsp).toBe(tagSignatures.nbsp.unicodeChar)
    expect(CHARACTER_TAGS.tab).toBe(tagSignatures.tab.unicodeChar)
    expect(CHARACTER_TAGS.lineFeed).toBe(tagSignatures.lineFeed.unicodeChar)
    expect(CHARACTER_TAGS.wordJoiner).toBe(tagSignatures.wordJoiner.placeholder)
  })

  test('every one of them has a mark: none is left to show as nothing', () => {
    for (const ch of Object.values(CHARACTER_TAGS)) {
      expect(specialCharMark(ch)).not.toBeNull()
    }
  })
})
