import React from 'react'
import {render, screen, fireEvent, act, waitFor} from '@testing-library/react'
import {fromJS} from 'immutable'
import {ModifyTeam} from './ModifyTeam'
import ManageActions from '../../actions/ManageActions'
import ModalsActions from '../../actions/ModalsActions'
import UserStore from '../../stores/UserStore'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'

jest.mock('../../actions/ManageActions')
jest.mock('../../actions/ModalsActions')
jest.mock('../../stores/UserStore')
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

const buildTeam = (overrides = {}) =>
  fromJS({
    id: 1,
    name: 'Team Rocket',
    type: 'team',
    pending_invitations: ['pending@member.com'],
    members: [
      {
        user: {
          uid: 10,
          first_name: 'John',
          last_name: 'Doe',
          email: 'john@doe.com',
        },
      },
      {
        user: {
          uid: 20,
          first_name: 'Jane',
          last_name: 'Smith',
          email: 'jane@smith.com',
        },
        user_metadata: {gplus_picture: 'http://example.com/pic.png'},
      },
    ],
    ...overrides,
  })

const renderModifyTeam = (team = buildTeam(), currentUid = 10) =>
  render(
    <ApplicationWrapperContext.Provider
      value={{userInfo: {user: {uid: currentUid}}}}
    >
      <ModifyTeam team={team} />
    </ApplicationWrapperContext.Provider>,
  )

afterEach(() => jest.clearAllMocks())

test('renders team name, member list and pending invitations', () => {
  renderModifyTeam()

  expect(screen.getByText('Team Rocket')).toBeInTheDocument()
  expect(screen.queryByLabelText('Team name')).not.toBeInTheDocument()
  expect(screen.getByText('Members (2)')).toBeInTheDocument()
  expect(screen.getByText('John Doe')).toBeInTheDocument()
  expect(screen.getByText('Jane Smith')).toBeInTheDocument()
  expect(screen.getByText('pending@member.com')).toBeInTheDocument()
  expect(screen.getByText('Pending user')).toBeInTheDocument()
})

const startEditingName = () => {
  fireEvent.click(screen.getByRole('button', {name: 'Edit team name'}))
  return screen.getByLabelText('Team name')
}

test('the pencil opens the name editor with the current name, focused', () => {
  renderModifyTeam()

  const input = startEditingName()

  expect(input).toHaveValue('Team Rocket')
  expect(input).toHaveFocus()
  expect(screen.getByRole('button', {name: 'Confirm'})).toBeInTheDocument()
})

test('editing the team name and pressing Enter calls ManageActions.changeTeamName', () => {
  ManageActions.changeTeamName.mockResolvedValue()
  const team = buildTeam()
  renderModifyTeam(team)

  const input = startEditingName()
  fireEvent.change(input, {target: {value: 'New Team Name'}})
  fireEvent.keyDown(input, {key: 'Enter'})

  expect(ManageActions.changeTeamName).toHaveBeenCalledWith(
    team.toJS(),
    'New Team Name',
  )
})

test('Confirm saves the new name and closes the editor', async () => {
  ManageActions.changeTeamName.mockResolvedValue()
  const team = buildTeam()
  renderModifyTeam(team)

  fireEvent.change(startEditingName(), {target: {value: 'Confirmed name'}})
  fireEvent.click(screen.getByRole('button', {name: 'Confirm'}))

  expect(ManageActions.changeTeamName).toHaveBeenCalledWith(
    team.toJS(),
    'Confirmed name',
  )
  await waitFor(() =>
    expect(screen.queryByLabelText('Team name')).not.toBeInTheDocument(),
  )
  expect(screen.getByText('Confirmed name')).toBeInTheDocument()
})

test('Confirm with the name unchanged closes the editor without saving', () => {
  renderModifyTeam()

  startEditingName()
  fireEvent.click(screen.getByRole('button', {name: 'Confirm'}))

  expect(ManageActions.changeTeamName).not.toHaveBeenCalled()
  expect(screen.queryByLabelText('Team name')).not.toBeInTheDocument()
})

test('shows the name validation error and keeps the editor open when the rename is rejected', async () => {
  ManageActions.changeTeamName.mockRejectedValue({
    errors: [{message: 'That name is not allowed'}],
  })
  renderModifyTeam()

  const input = startEditingName()
  fireEvent.change(input, {target: {value: 'http://example.com'}})
  fireEvent.click(screen.getByRole('button', {name: 'Confirm'}))

  expect(
    await screen.findByText('That name is not allowed'),
  ).toBeInTheDocument()
  expect(screen.getByLabelText('Team name')).toHaveValue('http://example.com')
})

test('the cancel button restores the original name without saving', () => {
  renderModifyTeam()

  fireEvent.change(startEditingName(), {target: {value: 'Discarded'}})
  fireEvent.click(screen.getByRole('button', {name: 'Cancel name change'}))

  expect(ManageActions.changeTeamName).not.toHaveBeenCalled()
  expect(screen.getByText('Team Rocket')).toBeInTheDocument()
  expect(screen.queryByLabelText('Team name')).not.toBeInTheDocument()
})

test('closing the name editor gives focus back to the pencil', () => {
  renderModifyTeam()

  startEditingName()
  fireEvent.click(screen.getByRole('button', {name: 'Cancel name change'}))

  expect(screen.getByRole('button', {name: 'Edit team name'})).toHaveFocus()
})

test('pressing Escape restores the original name without saving', () => {
  renderModifyTeam()

  const input = startEditingName()
  fireEvent.change(input, {target: {value: 'Discarded'}})
  fireEvent.keyDown(input, {key: 'Escape'})

  expect(ManageActions.changeTeamName).not.toHaveBeenCalled()
  expect(screen.getByText('Team Rocket')).toBeInTheDocument()
})

test('inviting members calls ManageActions.addUserToTeam and resets the field', () => {
  ManageActions.addUserToTeam.mockResolvedValue({})
  const team = buildTeam()
  renderModifyTeam(team)

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.click(screen.getByText('Invite members'))

  expect(ManageActions.addUserToTeam).toHaveBeenCalledWith(team, [
    'new@member.com',
  ])
})

test('pressing Enter on Done does not send the invitations', async () => {
  renderModifyTeam()

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.keyDown(screen.getByText('Done'), {key: 'Enter'})
  // The invitations would be sent on a later timer
  await new Promise((resolve) => setTimeout(resolve, 150))

  expect(ManageActions.addUserToTeam).not.toHaveBeenCalled()
})

test('the invite button is disabled until a valid email is added', () => {
  renderModifyTeam()
  expect(screen.getByText('Invite members')).toBeDisabled()

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  expect(screen.getByText('Invite members')).toBeEnabled()
})

test('personal teams hide the manage-members / invite section', () => {
  renderModifyTeam(buildTeam({type: 'personal'}))

  expect(screen.queryByTestId('emails-badge-mock')).not.toBeInTheDocument()
  expect(screen.queryByText('Invite members')).not.toBeInTheDocument()
})

test('resending an invite marks it as sent', () => {
  ManageActions.addUserToTeam.mockResolvedValue({})
  const team = buildTeam()
  renderModifyTeam(team)

  fireEvent.click(screen.getByText('Resend invite'))

  expect(ManageActions.addUserToTeam).toHaveBeenCalledWith(
    team,
    'pending@member.com',
  )
  expect(screen.getByText('Invite sent')).toBeInTheDocument()
  expect(screen.queryByText('Resend invite')).not.toBeInTheDocument()
})

test('searching filters the member list and shows "No results" when nothing matches', () => {
  renderModifyTeam()

  const search = screen.getByPlaceholderText('Search members')
  fireEvent.change(search, {target: {value: 'Jane'}})

  expect(screen.queryByText('John Doe')).not.toBeInTheDocument()
  expect(screen.getByText('Jane Smith')).toBeInTheDocument()

  fireEvent.change(search, {target: {value: 'nobody-matches'}})
  expect(screen.getByText('No results')).toBeInTheDocument()
})

test('the clear-search button empties the member search', () => {
  renderModifyTeam()

  const search = screen.getByPlaceholderText('Search members')
  fireEvent.change(search, {target: {value: 'Jane'}})
  fireEvent.click(screen.getByRole('button', {name: 'Clear member search'}))

  expect(search).toHaveValue('')
  expect(screen.getByText('John Doe')).toBeInTheDocument()
})

test('clicking Remove then Confirm removes another member without closing the modal', () => {
  const team = buildTeam()
  renderModifyTeam(team, 10)

  const removeButtons = screen.getAllByText('Remove')
  fireEvent.click(removeButtons[1]) // Jane Smith, uid 20

  expect(
    screen.getByText('Are you sure you want to remove this user?'),
  ).toBeInTheDocument()

  fireEvent.click(screen.getByText('Confirm'))

  expect(ManageActions.removeUserFromTeam).toHaveBeenCalled()
  expect(ModalsActions.onCloseModal).not.toHaveBeenCalled()
})

test('removing yourself closes the modal and shows the leave-team message', () => {
  const team = buildTeam()
  renderModifyTeam(team, 10)

  const removeButtons = screen.getAllByText('Remove')
  fireEvent.click(removeButtons[0]) // John Doe, uid 10 === current user

  expect(
    screen.getByText('Are you sure you want to leave this team?'),
  ).toBeInTheDocument()

  fireEvent.click(screen.getByText('Confirm'))

  expect(ManageActions.removeUserFromTeam).toHaveBeenCalled()
  expect(ModalsActions.onCloseModal).toHaveBeenCalledTimes(1)
})

test('shows the last-member deletion warning when the team has a single member', () => {
  const team = buildTeam({
    members: [
      {
        user: {
          uid: 10,
          first_name: 'John',
          last_name: 'Doe',
          email: 'john@doe.com',
        },
      },
    ],
  })
  renderModifyTeam(team, 10)

  fireEvent.click(screen.getByText('Remove'))

  expect(
    screen.getByText(
      'By removing the last member the team will be deleted. All projects will be moved to your Personal area.',
    ),
  ).toBeInTheDocument()
})

test('canceling a remove-member confirmation clears the pending state', () => {
  renderModifyTeam()

  const removeButtons = screen.getAllByText('Remove')
  fireEvent.click(removeButtons[0])
  expect(screen.getByText('Confirm')).toBeInTheDocument()

  fireEvent.click(screen.getByText('Cancel'))

  expect(ManageActions.removeUserFromTeam).not.toHaveBeenCalled()
  expect(screen.getAllByText('Remove').length).toBe(2)
})

test('clicking Done calls ModalsActions.onCloseModal', () => {
  renderModifyTeam()

  fireEvent.click(screen.getByText('Done'))

  expect(ModalsActions.onCloseModal).toHaveBeenCalledTimes(1)
})

test('re-renders when UserStore emits an update for this team', () => {
  const team = buildTeam()
  renderModifyTeam(team, 10)

  expect(UserStore.addListener).toHaveBeenCalled()
  const [, listener] = UserStore.addListener.mock.calls.find(
    ([eventName]) => eventName === 'UPDATE_TEAM',
  )

  const updatedTeam = buildTeam({
    members: [
      ...team.get('members').toJS(),
      {
        user: {
          uid: 30,
          first_name: 'New',
          last_name: 'Member',
          email: 'new@member.com',
        },
      },
    ],
  })
  act(() => listener(updatedTeam))

  expect(screen.getByText('New Member')).toBeInTheDocument()
})

const inviteRejection = {
  errors: [
    {
      code: 400,
      message: 'Wrong parameter: a member email address is not valid',
    },
  ],
}

test('a rejected invite shows the server message and keeps the addresses', async () => {
  ManageActions.addUserToTeam.mockRejectedValue(inviteRejection)
  renderModifyTeam()

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.click(screen.getByText('Invite members'))

  expect(await screen.findByRole('alert')).toHaveTextContent(
    'Wrong parameter: a member email address is not valid',
  )
  expect(screen.getByText('Invite members')).toBeEnabled()
})

test('a successful invite clears the addresses and shows no error', async () => {
  ManageActions.addUserToTeam.mockResolvedValue({})
  renderModifyTeam()

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.click(screen.getByText('Invite members'))

  await waitFor(() => expect(screen.getByText('Invite members')).toBeDisabled())
  expect(screen.queryByRole('alert')).not.toBeInTheDocument()
})

test('changing the addresses hides the invite error', async () => {
  ManageActions.addUserToTeam.mockRejectedValue(inviteRejection)
  renderModifyTeam()

  fireEvent.click(screen.getByTestId('emails-badge-mock'))
  fireEvent.click(screen.getByText('Invite members'))
  await screen.findByRole('alert')

  fireEvent.click(screen.getByTestId('emails-badge-mock'))

  expect(screen.queryByRole('alert')).not.toBeInTheDocument()
})

test('a rejected resend shows the server message and offers the resend again', async () => {
  ManageActions.addUserToTeam.mockRejectedValue(inviteRejection)
  renderModifyTeam()

  fireEvent.click(screen.getByText('Resend invite'))

  expect(await screen.findByRole('alert')).toHaveTextContent(
    'Wrong parameter: a member email address is not valid',
  )
  expect(screen.getByText('Resend invite')).toBeInTheDocument()
  expect(screen.queryByText('Invite sent')).not.toBeInTheDocument()
})
