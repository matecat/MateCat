import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import DeleteModal from './DeleteModal'

test('renders the text with Cancel and Delete buttons', () => {
  render(
    <DeleteModal
      text="This job will be deleted permanently."
      onClose={jest.fn()}
    />,
  )

  expect(
    screen.getByText('This job will be deleted permanently.'),
  ).toBeInTheDocument()
  expect(screen.getByRole('button', {name: 'Cancel'})).toBeInTheDocument()
  expect(screen.getByRole('button', {name: 'Delete'})).toBeInTheDocument()
})

test('Delete calls successCallback and closes the modal', () => {
  const successCallback = jest.fn()
  const onClose = jest.fn()
  render(
    <DeleteModal
      text="t"
      successCallback={successCallback}
      onClose={onClose}
    />,
  )

  fireEvent.click(screen.getByRole('button', {name: 'Delete'}))

  expect(successCallback).toHaveBeenCalledTimes(1)
  expect(onClose).toHaveBeenCalledTimes(1)
})

test('Delete keeps the modal open when closeOnSuccess is false', () => {
  const onClose = jest.fn()
  render(<DeleteModal text="t" closeOnSuccess={false} onClose={onClose} />)

  fireEvent.click(screen.getByRole('button', {name: 'Delete'}))

  expect(onClose).not.toHaveBeenCalled()
})

test('Cancel calls cancelCallback and closes without deleting', () => {
  const successCallback = jest.fn()
  const cancelCallback = jest.fn()
  const onClose = jest.fn()
  render(
    <DeleteModal
      text="t"
      successCallback={successCallback}
      cancelCallback={cancelCallback}
      onClose={onClose}
    />,
  )

  fireEvent.click(screen.getByRole('button', {name: 'Cancel'}))

  expect(cancelCallback).toHaveBeenCalledTimes(1)
  expect(onClose).toHaveBeenCalledTimes(1)
  expect(successCallback).not.toHaveBeenCalled()
})

test('accepts custom button labels', () => {
  render(
    <DeleteModal
      text="t"
      successText="Delete template"
      cancelText="Keep it"
      onClose={jest.fn()}
    />,
  )

  expect(
    screen.getByRole('button', {name: 'Delete template'}),
  ).toBeInTheDocument()
  expect(screen.getByRole('button', {name: 'Keep it'})).toBeInTheDocument()
})

test('uses the critical button for Delete', () => {
  render(<DeleteModal text="t" onClose={jest.fn()} />)

  expect(screen.getByRole('button', {name: 'Delete'}).className).toMatch(
    /critical/,
  )
})

test('declares a critical trash header icon for ModalContainer', () => {
  render(DeleteModal.headerIcon)

  expect(screen.getByTestId('modal-header-icon')).toHaveClass(
    'matecat-modal-icon-critical',
  )
})
