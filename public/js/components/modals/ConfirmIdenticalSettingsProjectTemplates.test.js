import React from 'react'
import {render, screen, fireEvent} from '@testing-library/react'
import {ConfirmIdenticalSettingsProjectTemplates} from './ConfirmIdenticalSettingsProjectTemplates'

test('renders content, template list and default question, and saves anyway', () => {
  const successCallback = jest.fn()
  const onClose = jest.fn()
  render(
    <ConfirmIdenticalSettingsProjectTemplates
      content="The template you're saving has the same settings as:"
      projectTemplatesInvolved={[{name: 'Template A'}]}
      successCallback={successCallback}
      onClose={onClose}
    />,
  )

  expect(
    screen.getByText("The template you're saving has the same settings as:"),
  ).toHaveClass('matecat-modal-supporting')
  expect(screen.getByText('Template A')).toBeInTheDocument()
  expect(screen.getByText('Do you want to save it anyway?')).toBeInTheDocument()

  const saveButton = screen.getByRole('button', {name: 'Save anyway'})
  expect(saveButton.className).toMatch(/primary/)
  fireEvent.click(saveButton)
  expect(successCallback).toHaveBeenCalledTimes(1)
  expect(onClose).toHaveBeenCalledTimes(1)
})

test('calls cancelCallback on Cancel', () => {
  const cancelCallback = jest.fn()
  render(
    <ConfirmIdenticalSettingsProjectTemplates
      content="c"
      projectTemplatesInvolved={[]}
      successCallback={jest.fn()}
      cancelCallback={cancelCallback}
      onClose={jest.fn()}
    />,
  )

  fireEvent.click(screen.getByRole('button', {name: 'Cancel'}))
  expect(cancelCallback).toHaveBeenCalledTimes(1)
})

test('declares a warning icon for ModalContainer', () => {
  render(ConfirmIdenticalSettingsProjectTemplates.headerIcon)

  expect(screen.getByTestId('modal-header-icon')).toHaveClass(
    'matecat-modal-icon-warning',
  )
})
