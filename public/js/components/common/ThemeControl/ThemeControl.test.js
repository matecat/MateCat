import React from 'react'
import {render, screen, act, fireEvent} from '@testing-library/react'
import {ThemeControl} from './ThemeControl'
import {THEME_STORAGE_KEY} from '../../../utils/theme'

beforeEach(() => {
  window.localStorage.clear()
  window.matchMedia = jest.fn(() => ({matches: false}))
})

const changeInAnotherTab = (value) =>
  act(() => {
    if (value) window.localStorage.setItem(THEME_STORAGE_KEY, value)
    else window.localStorage.removeItem(THEME_STORAGE_KEY)
    window.dispatchEvent(
      new StorageEvent('storage', {key: THEME_STORAGE_KEY, newValue: value}),
    )
  })

test('follows a theme chosen in another tab', () => {
  render(<ThemeControl name="theme" labelledBy="theme-label" showHint />)
  expect(screen.getByRole('radio', {name: 'System'})).toBeChecked()

  changeInAnotherTab('dark')
  expect(screen.getByRole('radio', {name: 'Dark'})).toBeChecked()
  expect(screen.getByText('Matecat stays dark.')).toBeInTheDocument()

  changeInAnotherTab(null)
  expect(screen.getByRole('radio', {name: 'System'})).toBeChecked()
})

test('lets another tab replace a choice that could not be stored', () => {
  render(<ThemeControl name="theme" labelledBy="theme-label" />)
  const setItem = jest
    .spyOn(Storage.prototype, 'setItem')
    .mockImplementation(() => {
      throw new Error('QuotaExceededError')
    })
  fireEvent.click(screen.getByRole('radio', {name: 'Light'}))
  setItem.mockRestore()
  expect(screen.getByRole('radio', {name: 'Light'})).toBeChecked()

  changeInAnotherTab(null)
  expect(screen.getByRole('radio', {name: 'System'})).toBeChecked()
})

test('stops listening once unmounted', () => {
  const {unmount} = render(
    <ThemeControl name="theme" labelledBy="theme-label" />,
  )
  const removeEventListener = jest.spyOn(window, 'removeEventListener')
  unmount()
  expect(removeEventListener).toHaveBeenCalledWith(
    'storage',
    expect.any(Function),
  )
  removeEventListener.mockRestore()
})
