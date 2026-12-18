import React from 'react'
import {render, screen, fireEvent} from '@testing-library/react'
import {ConfirmDeleteResourceProjectTemplates} from './ConfirmDeleteResourceProjectTemplates'
import ConfirmMessageModal from './ConfirmMessageModal'

test('renders content, template list and default footer, and wires up successCallback', () => {
  const successCallback = jest.fn()
  const onClose = jest.fn()
  const {container} = render(
    <ConfirmDeleteResourceProjectTemplates
      content="Remove this glossary?"
      projectTemplatesInvolved={[{name: 'Template A'}]}
      successCallback={successCallback}
      onClose={onClose}
    />,
  )

  const wrapper = container.querySelector(
    '.confirm-delete-resource-project-templates',
  )
  expect(wrapper).toHaveTextContent('Remove this glossary?')
  expect(screen.getByText('Template A')).toBeInTheDocument()
  expect(wrapper).toHaveTextContent(
    'If you confirm, it will be removed from the template(s).',
  )

  fireEvent.click(screen.getByRole('button', {name: 'Delete'}))
  expect(successCallback).toHaveBeenCalledTimes(1)
  expect(onClose).toHaveBeenCalledTimes(1)

  fireEvent.click(screen.getByText('Cancel'))
})

test('renders a custom footerContent when provided', () => {
  const {container} = render(
    <ConfirmDeleteResourceProjectTemplates
      content="c"
      projectTemplatesInvolved={[]}
      successCallback={jest.fn()}
      footerContent="Custom footer text"
      onClose={jest.fn()}
    />,
  )

  expect(
    container.querySelector('.confirm-delete-resource-project-templates'),
  ).toHaveTextContent('Custom footer text')
})

test('shows the content as supporting text and a critical Delete button', () => {
  render(
    <ConfirmDeleteResourceProjectTemplates
      content="This glossary is used in these project templates:"
      projectTemplatesInvolved={[{name: 'Template A'}]}
      successCallback={jest.fn()}
      onClose={jest.fn()}
    />,
  )

  expect(
    screen.getByText('This glossary is used in these project templates:'),
  ).toHaveClass('matecat-modal-supporting')
  expect(screen.getByRole('button', {name: 'Delete'}).className).toMatch(
    /critical/,
  )
})

test('declares a critical trash icon for ModalContainer', () => {
  render(ConfirmDeleteResourceProjectTemplates.headerIcon)

  expect(screen.getByTestId('modal-header-icon')).toHaveClass(
    'matecat-modal-icon-critical',
  )
})

test('ConfirmMessageModal keeps a primary confirm button by default', () => {
  render(
    <ConfirmMessageModal
      text="t"
      successText="Confirm"
      successCallback={jest.fn()}
      onClose={jest.fn()}
    />,
  )

  expect(screen.getByRole('button', {name: 'Confirm'}).className).toMatch(
    /primary/,
  )
})
