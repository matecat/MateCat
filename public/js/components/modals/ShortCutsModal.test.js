import React from 'react'
import {render, screen, fireEvent, waitFor} from '@testing-library/react'
import ShortCutsModal, {getKeyLabel} from './ShortCutsModal'
import {isMacOS} from '../../utils/Utils'

jest.mock('../../utils/Utils', () => ({
  isMacOS: jest.fn(),
}))
jest.mock('../../utils/shortcuts', () => ({
  Shortcuts: {
    group1: {
      label: 'Editing',
      events: [
        {
          label: 'Save',
          keystrokes: {mac: 'cmd+s', standard: 'ctrl+s'},
        },
      ],
    },
    ungrouped: {
      events: [
        {
          label: 'Hidden group (no label)',
          keystrokes: {mac: 'cmd+x', standard: 'ctrl+x'},
        },
      ],
    },
  },
}))

afterEach(() => jest.clearAllMocks())

test('renders shortcut groups using mac keystrokes on macOS', () => {
  isMacOS.mockReturnValue(true)
  const {container} = render(<ShortCutsModal onClose={jest.fn()} />)

  expect(
    screen.getByText('Keyboard shortcuts you can use in the editor.'),
  ).toHaveClass('matecat-modal-supporting')
  expect(screen.getByText('Editing')).toBeInTheDocument()
  expect(screen.getByText('Save')).toBeInTheDocument()
  const keys = [...container.querySelectorAll('kbd.shortcut-key')].map(
    (key) => key.textContent,
  )
  expect(keys).toEqual(['Cmd', 'S'])
  // groups without a label are not rendered as a section
  expect(screen.queryByText('Hidden group (no label)')).not.toBeInTheDocument()
})

test('renders standard keystrokes on non-macOS', () => {
  isMacOS.mockReturnValue(false)
  const {container} = render(<ShortCutsModal onClose={jest.fn()} />)

  const keys = [...container.querySelectorAll('kbd.shortcut-key')].map(
    (key) => key.textContent,
  )
  expect(keys).toEqual(['Ctrl', 'S'])
})

test('getKeyLabel names special keys and uppercases the others', () => {
  expect(getKeyLabel('meta')).toBe('Cmd')
  expect(getKeyLabel('return')).toBe('Enter')
  expect(getKeyLabel('down')).toBe('Arrow down')
  expect(getKeyLabel('bracketLeft')).toBe('[')
  expect(getKeyLabel('h')).toBe('H')
  // keystrokes written with spaces around the plus sign
  expect(getKeyLabel(' Alt ')).toBe('Alt')
  expect(getKeyLabel(' Arrows/Enter')).toBe('Arrows/Enter')
})

test('pressing Escape calls onClose', () => {
  isMacOS.mockReturnValue(true)
  const onClose = jest.fn()
  render(<ShortCutsModal onClose={onClose} />)

  fireEvent.keyUp(document, {key: 'Escape'})

  expect(onClose).toHaveBeenCalledTimes(1)
})

test('other keys do not call onClose', () => {
  isMacOS.mockReturnValue(true)
  const onClose = jest.fn()
  render(<ShortCutsModal onClose={onClose} />)

  fireEvent.keyUp(document, {key: 'Enter'})

  expect(onClose).not.toHaveBeenCalled()
})

test('removes the keyup listener on unmount', () => {
  isMacOS.mockReturnValue(true)
  const onClose = jest.fn()
  const {unmount} = render(<ShortCutsModal onClose={onClose} />)

  unmount()
  fireEvent.keyUp(document, {key: 'Escape'})

  expect(onClose).not.toHaveBeenCalled()
})

test('takes the focus once open, so the list scrolls without a click', async () => {
  isMacOS.mockReturnValue(true)
  const {container} = render(<ShortCutsModal onClose={jest.fn()} />)

  await waitFor(() =>
    expect(container.querySelector('.shortcuts-modal-groups')).toHaveFocus(),
  )
})
