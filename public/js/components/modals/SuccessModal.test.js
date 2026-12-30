import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import SuccessModal from './SuccessModal'
import ModalsActions from '../../actions/ModalsActions'

jest.mock('../../actions/ModalsActions', () => ({
  __esModule: true,
  default: {onCloseModal: jest.fn()},
}))

beforeEach(() => jest.clearAllMocks())

test('renders the title and the provided text', () => {
  render(<SuccessModal title="Registration complete" text="All good" />)

  expect(
    screen.getByRole('heading', {name: 'Registration complete'}),
  ).toBeInTheDocument()
  expect(screen.getByText('All good')).toBeInTheDocument()
})

test('renders no confirm button without confirmText', () => {
  render(<SuccessModal text="All good" />)

  expect(screen.getAllByRole('button')).toHaveLength(1)
})

test('the close button closes the modal', () => {
  render(<SuccessModal text="All good" />)

  fireEvent.click(screen.getByTestId('success-modal-close'))
  expect(ModalsActions.onCloseModal).toHaveBeenCalled()
})

test('the confirm button calls onConfirm and closes the modal', () => {
  const onConfirm = jest.fn()
  render(
    <SuccessModal
      text="All good"
      confirmText="Start translating"
      onConfirm={onConfirm}
    />,
  )

  fireEvent.click(screen.getByRole('button', {name: 'Start translating'}))
  expect(onConfirm).toHaveBeenCalled()
  expect(ModalsActions.onCloseModal).toHaveBeenCalled()
})

test('the confirm button closes the modal without onConfirm', () => {
  render(<SuccessModal text="All good" confirmText="Start translating" />)

  fireEvent.click(screen.getByRole('button', {name: 'Start translating'}))
  expect(ModalsActions.onCloseModal).toHaveBeenCalled()
})

test('the close and confirm buttons are named and reachable with Tab', () => {
  render(<SuccessModal title="Done" confirmText="Start translating" />)

  expect(screen.getByRole('button', {name: 'Close'})).toHaveAttribute(
    'tabindex',
    '0',
  )
  expect(
    screen.getByRole('button', {name: 'Start translating'}),
  ).toHaveAttribute('tabindex', '0')
})
