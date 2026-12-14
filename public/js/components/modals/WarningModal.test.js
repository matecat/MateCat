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

  expect(
    document.querySelector('.matecat-modal-icon-warning svg'),
  ).not.toBeNull()
})
