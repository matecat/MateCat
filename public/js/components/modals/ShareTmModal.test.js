import React from 'react'
import {render, screen, fireEvent, waitFor} from '@testing-library/react'
import ShareTmModal from './ShareTmModal'
import {shareTmKey} from '../../api/shareTmKey'
import CatToolActions from '../../actions/CatToolActions'
import userEvent from '@testing-library/user-event'

jest.mock('../../api/shareTmKey')
jest.mock('../../actions/CatToolActions')

const user = {
  uid: 1,
  first_name: 'John',
  last_name: 'Doe',
  email: 'john@doe.com',
}
const users = [
  {uid: 2, first_name: 'Jane', last_name: 'Smith', email: 'jane@smith.com'},
]

const renderModal = (props = {}) =>
  render(
    <ShareTmModal
      description="My TM"
      tmKey="abc123"
      user={user}
      users={users}
      callback={jest.fn()}
      onClose={jest.fn()}
      {...props}
    />,
  )

const typeEmails = (text) =>
  fireEvent.change(screen.getByTestId('email-input'), {target: {value: text}})

afterEach(() => jest.clearAllMocks())

test('renders the owners list including the current user', () => {
  renderModal()

  expect(screen.getByText(/John Doe \(you\)/)).toBeInTheDocument()
  expect(screen.getByText('Jane Smith')).toBeInTheDocument()
  expect(screen.getByText(/My TM/)).toBeInTheDocument()
  expect(screen.getByLabelText('Resource key')).toHaveValue('abc123')
})

test('an invalid email becomes a pill and keeps Share disabled', () => {
  renderModal()

  expect(screen.getByRole('button', {name: 'Share'})).toBeDisabled()

  typeEmails('not-an-email,')

  expect(screen.getByText('not-an-email')).toBeInTheDocument()
  expect(screen.getByRole('button', {name: 'Share'})).toBeDisabled()
  expect(shareTmKey).not.toHaveBeenCalled()
})

test('sharing with valid emails calls the API with them, notifies success and closes the modal', async () => {
  shareTmKey.mockResolvedValue()
  const callback = jest.fn()
  const onClose = jest.fn()
  renderModal({callback, onClose})

  typeEmails('valid@example.com, other@example.com,')
  fireEvent.click(screen.getByRole('button', {name: 'Share'}))

  expect(shareTmKey).toHaveBeenCalledWith({
    key: 'abc123',
    description: 'My TM',
    emails: 'valid@example.com,other@example.com',
  })

  await waitFor(() => expect(callback).toHaveBeenCalledTimes(1))
  expect(onClose).toHaveBeenCalledTimes(1)
  expect(CatToolActions.addNotification).toHaveBeenCalledWith(
    expect.objectContaining({title: 'Resource shared', type: 'success'}),
  )
})

test('Enter on the emails field turns the typed email into a pill, a second Enter shares', () => {
  shareTmKey.mockResolvedValue()
  renderModal()

  const input = screen.getByTestId('email-input')
  typeEmails('valid@example.com')
  fireEvent.keyDown(input, {key: 'Enter'})

  expect(screen.getByText('valid@example.com')).toBeInTheDocument()
  expect(shareTmKey).not.toHaveBeenCalled()

  fireEvent.keyDown(input, {key: 'Enter'})

  expect(shareTmKey).toHaveBeenCalledWith(
    expect.objectContaining({emails: 'valid@example.com'}),
  )
})

test('Enter does not share while an email is invalid', () => {
  renderModal()

  const input = screen.getByTestId('email-input')
  typeEmails('not-an-email,')
  fireEvent.keyDown(input, {key: 'Enter'})

  expect(shareTmKey).not.toHaveBeenCalled()
})

test('shows an API error message when sharing fails and clears it when the emails change', async () => {
  shareTmKey.mockRejectedValue([{message: 'Sharing failed'}])
  renderModal()

  typeEmails('valid@example.com,')
  fireEvent.click(screen.getByRole('button', {name: 'Share'}))

  expect(await screen.findByText('Sharing failed')).toBeInTheDocument()

  typeEmails('other@example.com,')

  expect(screen.queryByText('Sharing failed')).not.toBeInTheDocument()
})

test('copies the resource key to the clipboard', () => {
  const writeText = jest.fn().mockResolvedValue()
  Object.assign(navigator, {clipboard: {writeText}})
  renderModal()

  fireEvent.click(screen.getByRole('button', {name: /copy/i}))

  expect(writeText).toHaveBeenCalledWith('abc123')
})

test('Cancel closes the modal without sharing', () => {
  const onClose = jest.fn()
  renderModal({onClose})

  fireEvent.click(screen.getByRole('button', {name: 'Cancel'}))

  expect(onClose).toHaveBeenCalledTimes(1)
  expect(shareTmKey).not.toHaveBeenCalled()
})

test('holding Enter down shares once', () => {
  shareTmKey.mockResolvedValue()
  renderModal()

  const input = screen.getByTestId('email-input')
  typeEmails('valid@example.com,')
  fireEvent.keyDown(input, {key: 'Enter'})
  fireEvent.keyDown(input, {key: 'Enter', repeat: true})
  fireEvent.keyDown(input, {key: 'Enter', repeat: true})

  expect(shareTmKey).toHaveBeenCalledTimes(1)
})

test('Enter on the emails box does not share while an email is still being typed', () => {
  renderModal()

  typeEmails('first@example.com,')
  typeEmails('second@example.com')
  fireEvent.keyDown(screen.getByTestId('email-area'), {key: 'Enter'})

  expect(shareTmKey).not.toHaveBeenCalled()
})

test('Copy, Cancel and Share are reachable with Tab', () => {
  renderModal()

  for (const name of [/copy/i, 'Cancel', 'Share']) {
    expect(screen.getByRole('button', {name})).toHaveAttribute('tabindex', '0')
  }
})

test('Share sends one request at a time, and again after a failure', async () => {
  let rejectShare
  shareTmKey.mockImplementation(
    () => new Promise((resolve, reject) => (rejectShare = reject)),
  )
  renderModal()

  typeEmails('valid@example.com,')
  const share = screen.getByRole('button', {name: 'Share'})
  fireEvent.click(share)
  fireEvent.click(share)
  expect(shareTmKey).toHaveBeenCalledTimes(1)

  rejectShare([{message: 'Sharing failed'}])
  expect(await screen.findByText('Sharing failed')).toBeInTheDocument()

  fireEvent.click(share)
  expect(shareTmKey).toHaveBeenCalledTimes(2)
})

test('an email typed and left with Tab is shared too', async () => {
  shareTmKey.mockResolvedValue()
  const user = userEvent.setup()
  renderModal()

  const input = screen.getByTestId('email-input')
  await user.type(input, 'first@example.com,second@example.com')
  // Keyboard only: a click outside the field would commit the email anyway
  await user.tab()
  await user.tab()
  expect(screen.getByRole('button', {name: 'Share'})).toHaveFocus()
  await user.keyboard('{Enter}')

  expect(shareTmKey).toHaveBeenCalledWith(
    expect.objectContaining({
      emails: 'first@example.com,second@example.com',
    }),
  )
})
