import React from 'react'
import {render, screen, fireEvent, waitFor, act} from '@testing-library/react'
import {CreateTeam} from './CreateTeam'
import ManageActions from '../../actions/ManageActions'
import ModalsActions from '../../actions/ModalsActions'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'

jest.mock('../../actions/ManageActions')
jest.mock('../../actions/ModalsActions')
jest.mock('../common/EmailsBadge/EmailsBadge', () => ({
  SPECIALS_SEPARATORS: {EnterKey: 'Enter'},
  EmailsBadge: ({onChange}) => (
    <button
      data-testid="emails-badge-mock"
      onClick={() => onChange(['new@member.com'])}
    >
      add emails
    </button>
  ),
}))

const renderCreateTeam = (userInfo) =>
  render(
    <ApplicationWrapperContext.Provider value={{userInfo}}>
      <CreateTeam />
    </ApplicationWrapperContext.Provider>,
  )

afterEach(() => jest.clearAllMocks())

test('the Create button is disabled until a name and valid emails are provided', () => {
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  expect(screen.getByText('Create team')).toBeDisabled()

  fireEvent.change(screen.getByPlaceholderText('Enter a team name'), {
    target: {value: 'My Team'},
  })
  expect(screen.getByText('Create team')).toBeDisabled()

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  expect(screen.getByText('Create team')).toBeEnabled()
})

test('clicking Create calls ManageActions.createTeam and closes the modal', async () => {
  ManageActions.createTeam.mockResolvedValue()
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  fireEvent.change(screen.getByPlaceholderText('Enter a team name'), {
    target: {value: 'My Team'},
  })
  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.click(screen.getByText('Create team'))

  expect(ManageActions.createTeam).toHaveBeenCalledWith('My Team', [
    'new@member.com',
  ])
  await waitFor(() =>
    expect(ModalsActions.onCloseModal).toHaveBeenCalledTimes(1),
  )
})

test('shows the name validation error and keeps the modal open when creation is rejected', async () => {
  ManageActions.createTeam.mockRejectedValue({
    errors: [{message: 'That name is not allowed'}],
  })
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  fireEvent.change(screen.getByPlaceholderText('Enter a team name'), {
    target: {value: 'http://example.com'},
  })
  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.click(screen.getByText('Create team'))

  expect(
    await screen.findByText('That name is not allowed'),
  ).toBeInTheDocument()
  expect(ModalsActions.onCloseModal).not.toHaveBeenCalled()
})

test('pressing Enter submits when the form is valid', async () => {
  ManageActions.createTeam.mockResolvedValue()
  const {container} = renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  fireEvent.change(screen.getByPlaceholderText('Enter a team name'), {
    target: {value: 'My Team'},
  })
  fireEvent.click(screen.getByTestId('emails-badge-mock'))

  jest.useFakeTimers()
  fireEvent.keyDown(container.querySelector('.team-modal-create'), {
    key: 'Enter',
  })
  await act(async () => {
    jest.advanceTimersByTime(100)
  })
  jest.useRealTimers()

  expect(ManageActions.createTeam).toHaveBeenCalledWith('My Team', [
    'new@member.com',
  ])
})

test('shows the current user name and short name avatar when there is no gplus metadata', () => {
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  expect(screen.getByText('John Doe')).toBeInTheDocument()
  expect(screen.getByText('john@doe.com')).toBeInTheDocument()
})

test('shows the gplus avatar image when metadata is present', () => {
  const {container} = renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: {gplus_picture: 'pic.png'},
  })

  expect(container.querySelector('img')).toHaveAttribute('src', 'pic.png')
})

test('clicking Cancel closes the modal without creating the team', () => {
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  fireEvent.click(screen.getByText('Cancel'))

  expect(ModalsActions.onCloseModal).toHaveBeenCalledTimes(1)
  expect(ManageActions.createTeam).not.toHaveBeenCalled()
})

test('labels the team name field', () => {
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  expect(screen.getByLabelText('Team name')).toHaveAttribute(
    'placeholder',
    'Enter a team name',
  )
})

test('pressing Enter on Cancel does not create the team', async () => {
  renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  fireEvent.change(screen.getByPlaceholderText('Enter a team name'), {
    target: {value: 'My Team'},
  })
  fireEvent.click(screen.getByTestId('emails-badge-mock'))

  jest.useFakeTimers()
  fireEvent.keyDown(screen.getByRole('button', {name: 'Cancel'}), {
    key: 'Enter',
  })
  await act(async () => {
    jest.advanceTimersByTime(100)
  })
  jest.useRealTimers()

  expect(ManageActions.createTeam).not.toHaveBeenCalled()
})

test('closing the modal right after Enter does not create the team', async () => {
  const {unmount} = renderCreateTeam({
    user: {first_name: 'John', last_name: 'Doe', email: 'john@doe.com'},
    metadata: null,
  })

  const nameInput = screen.getByPlaceholderText('Enter a team name')
  fireEvent.change(nameInput, {target: {value: 'My Team'}})
  fireEvent.click(screen.getByTestId('emails-badge-mock'))

  jest.useFakeTimers()
  fireEvent.keyDown(nameInput, {key: 'Enter'})
  unmount()
  await act(async () => {
    jest.advanceTimersByTime(100)
  })
  jest.useRealTimers()

  expect(ManageActions.createTeam).not.toHaveBeenCalled()
})
