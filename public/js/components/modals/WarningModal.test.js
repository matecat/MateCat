import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import WarningModal from './WarningModal'

test('renders the text and the default Got it button like AlertModal', () => {
  render(<WarningModal text="Careful" onClose={jest.fn()} />)

  expect(screen.getByText('Careful')).toBeInTheDocument()
  expect(screen.getByRole('button', {name: 'Got it'})).toBeInTheDocument()
})

test('the button calls successCallback and closes on success', () => {
  const successCallback = jest.fn()
  const onClose = jest.fn()
  render(
    <WarningModal
      text="t"
      successCallback={successCallback}
      closeOnSuccess
      onClose={onClose}
    />,
  )

  fireEvent.click(screen.getByRole('button', {name: 'Got it'}))

  expect(successCallback).toHaveBeenCalledTimes(1)
  expect(onClose).toHaveBeenCalledTimes(1)
})

test('declares a warning header icon for ModalContainer', () => {
  render(WarningModal.headerIcon)

  expect(screen.getByTestId('modal-header-icon')).toHaveClass(
    'matecat-modal-icon-warning',
  )
})

test('shows no Cancel button by default', () => {
  render(<WarningModal text="t" onClose={jest.fn()} />)

  expect(screen.queryByRole('button', {name: 'Cancel'})).not.toBeInTheDocument()
})

test('shows a Cancel button that calls cancelCallback and closes', () => {
  const cancelCallback = jest.fn()
  const successCallback = jest.fn()
  const onClose = jest.fn()
  render(
    <WarningModal
      text="t"
      successText="Continue"
      cancelText="Go back"
      cancelCallback={cancelCallback}
      successCallback={successCallback}
      onClose={onClose}
    />,
  )

  fireEvent.click(screen.getByRole('button', {name: 'Go back'}))

  expect(cancelCallback).toHaveBeenCalledTimes(1)
  expect(successCallback).not.toHaveBeenCalled()
  expect(onClose).toHaveBeenCalledTimes(1)
  expect(screen.getByRole('button', {name: 'Continue'})).toBeInTheDocument()
})

test('shows a default Cancel label when only cancelCallback is passed', () => {
  render(
    <WarningModal text="t" cancelCallback={jest.fn()} onClose={jest.fn()} />,
  )

  expect(screen.getByRole('button', {name: 'Cancel'})).toBeInTheDocument()
})
