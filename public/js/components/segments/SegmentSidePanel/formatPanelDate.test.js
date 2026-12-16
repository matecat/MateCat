import {formatPanelDate} from './formatPanelDate'

test('reads the server format, unix seconds and dates alike', () => {
  const fromString = formatPanelDate('2026-01-02 10:30:00')
  expect(fromString).toMatch(/2026/)
  expect(formatPanelDate(new Date('2026-01-02T10:30:00'))).toBe(fromString)
  expect(
    formatPanelDate(new Date('2026-01-02T10:30:00').getTime() / 1000),
  ).toBe(fromString)
})

test('passes through what it cannot read', () => {
  expect(formatPanelDate('not a date')).toBe('not a date')
  expect(formatPanelDate(undefined)).toBe('')
  expect(formatPanelDate(null)).toBe('')
  expect(formatPanelDate('')).toBe('')
})
