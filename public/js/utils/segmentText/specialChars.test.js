import {
  CHARACTER_TAGS,
  LINE_BREAK,
  SPECIAL_CHARS,
  TAB,
  specialCharMark,
  specialCharsPattern,
} from './specialChars'
import {tagSignatures} from './tagModel'

// Ordinary text and the characters of the table.
const CANDIDATES = [
  'a',
  '°',
  ' ',
  '\t',
  '\n',
  '\r',
  '⁦',
  ...Object.keys(SPECIAL_CHARS),
]

describe('specialCharMark', () => {
  test('the tab and the line break always have their mark, ordinary text none', () => {
    expect(specialCharMark('\t')).toBe(TAB)
    expect(specialCharMark('\n')).toBe(LINE_BREAK)
    expect(specialCharMark('a')).toBeNull()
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

describe('control characters', () => {
  test.each([
    ['\u202a', 'LRE', 'Left-to-right embedding (U+202A)'],
    ['\u202e', 'RLO', 'Right-to-left override (U+202E)'],
    ['\u2068', 'FSI', 'First strong isolate (U+2068)'],
    ['\u0000', 'NUL', 'Null (U+0000)'],
    ['\u0007', 'BEL', 'Bell (U+0007)'],
    ['\u007f', 'DEL', 'Delete (U+007F)'],
    ['\u0080', '0080', 'Control character (U+0080)'],
    ['\u009f', '009F', 'Control character (U+009F)'],
    ['\ufffc', 'FFFC', 'Object replacement character (U+FFFC)'],
  ])(
    '%j is marked %s, with its name and code as tooltip',
    (ch, label, title) => {
      expect(specialCharMark(ch)).toMatchObject({label, title})
    },
  )

  test('the first character after the controls is ordinary text', () => {
    // the non-breaking space follows U+009F, and has the mark of a space
    expect(specialCharMark('\u00a0').label).toBe('\u00b0')
    expect(specialCharMark('\u00a1')).toBeNull()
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
