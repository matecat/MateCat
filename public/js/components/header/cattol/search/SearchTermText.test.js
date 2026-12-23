import React from 'react'
import {render, screen} from '@testing-library/react'
import {SearchTermText} from './SearchTermText'

const showTerm = (term) => {
  render(
    <p data-testid="summary">
      <SearchTermText term={term} />
    </p>,
  )
  return screen.getByTestId('summary')
}

test('an ordinary term is its text', () => {
  expect(showTerm('hello world')).toHaveTextContent('hello world')
  expect(screen.queryByLabelText(/U\+/)).not.toBeInTheDocument()
})

test.each([
  ['narrow no-break space', '\u202f', 'Narrow non-breaking space (U+202F)'],
  ['right-to-left mark', '\u200f', 'Right-to-left mark (U+200F)'],
  ['zero-width space', '\u200b', 'Zero-width space (U+200B)'],
  ['tab', '\t', 'Tab (U+0009)'],
])('draws a %s with its mark and keeps the term as it is', (_, ch, title) => {
  const summary = showTerm(`a${ch}b`)
  expect(screen.getByLabelText(title)).toHaveClass('special-char-mark')
  expect(summary).toHaveTextContent(new RegExp(`^a${ch}b$`, 'u'), {
    normalizeWhitespace: false,
  })
})

test('reads typed markup as text, not as tags', () => {
  expect(showTerm('<g id="1">&amp;\u202f')).toHaveTextContent(
    '<g id="1">&amp;\u202f',
    {normalizeWhitespace: false},
  )
})
