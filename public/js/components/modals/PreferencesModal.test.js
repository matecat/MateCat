import React from 'react'
import {render, screen, fireEvent, waitFor} from '@testing-library/react'
import PreferencesModal from './PreferencesModal'
import {getUserApiKey} from '../../api/getUserApiKey'
import {createUserApiKey} from '../../api/createUserApiKey'
import {deleteUserApiKey} from '../../api/deleteUserApiKey'
import {connectedServicesGDrive} from '../../api/connectedServicesGDrive'
import {modifyUserInfo} from '../../api/modifyUserInfo/modifyUser'
import {updateCommunicationEmail} from '../../api/updateCommunicationEmail'
import UserStore from '../../stores/UserStore'
import ModalsActions from '../../actions/ModalsActions'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'

jest.mock('../../api/getUserApiKey')
jest.mock('../../api/createUserApiKey')
jest.mock('../../api/deleteUserApiKey')
jest.mock('../../api/connectedServicesGDrive')
jest.mock('../../api/modifyUserInfo/modifyUser')
jest.mock('../../api/updateCommunicationEmail')
jest.mock('../../api/getUserData')
jest.mock('../../actions/UserActions')
jest.mock('../../stores/UserStore')
jest.mock('../../actions/ModalsActions')

const baseUserInfo = () => ({
  user: {
    uid: 1,
    first_name: 'John',
    last_name: 'Doe',
    email: 'john@doe.com',
    communication_email: 'news@doe.com',
    has_password: true,
  },
  metadata: null,
  connected_services: [],
})

const renderModal = ({
  userInfo = baseUserInfo(),
  setUserInfo = jest.fn(),
  logout = jest.fn(),
  props = {},
} = {}) => {
  return render(
    <ApplicationWrapperContext.Provider value={{userInfo, setUserInfo, logout}}>
      <PreferencesModal {...props} />
    </ApplicationWrapperContext.Provider>,
  )
}

const originalConfig = {...global.config}

beforeEach(() => {
  global.config = {
    ...originalConfig,
    isAnInternalUser: false,
    googleDriveEnabled: false,
    userShortName: 'JD',
    gdriveAuthURL: 'https://gdrive.example',
  }
  UserStore.getDefaultConnectedService.mockReturnValue(undefined)
  getUserApiKey.mockResolvedValue(null)
})

afterEach(() => {
  jest.clearAllMocks()
  global.config = {...originalConfig}
})

test('shows the "no api key" message when the user has no credentials and is not internal', async () => {
  getUserApiKey.mockResolvedValue(null)
  renderModal()

  await waitFor(() =>
    expect(
      screen.getByText(/There is no API key associated to your account/),
    ).toBeInTheDocument(),
  )
  expect(screen.queryByText('Generate')).not.toBeInTheDocument()
})

test('internal users can generate, copy and delete an API key', async () => {
  getUserApiKey.mockResolvedValue(null)
  global.config.isAnInternalUser = true
  createUserApiKey.mockResolvedValue({
    api_key: 'key123',
    api_secret: 'secret123',
  })
  Object.assign(navigator, {
    clipboard: {writeText: jest.fn()},
  })
  deleteUserApiKey.mockResolvedValue()

  renderModal()

  await waitFor(() =>
    expect(screen.getByText('No API Key associated to your account')),
  )
  fireEvent.click(screen.getByText('Generate'))

  await waitFor(() => expect(screen.getByDisplayValue('key123')))
  expect(screen.getByDisplayValue('secret123')).toBeInTheDocument()

  fireEvent.click(screen.getByText('Copy'))
  expect(navigator.clipboard.writeText).toHaveBeenCalledWith('key123-secret123')
  expect(screen.getByText('Copied')).toBeInTheDocument()

  fireEvent.click(screen.getByText('Delete'))
  expect(
    screen.getByText('Are you sure you want to delete the token?'),
  ).toBeInTheDocument()

  fireEvent.click(screen.getByText('Cancel'))
  expect(
    screen.queryByText('Are you sure you want to delete the token?'),
  ).not.toBeInTheDocument()

  fireEvent.click(screen.getByText('Delete'))
  fireEvent.click(screen.getByText('Delete'))

  await waitFor(() => expect(deleteUserApiKey).toHaveBeenCalledTimes(1))
  await waitFor(() =>
    expect(
      screen.getByText('No API Key associated to your account'),
    ).toBeInTheDocument(),
  )
})

test('shows existing credentials as a read-only textarea when not freshly created', async () => {
  getUserApiKey.mockResolvedValue({
    api_key: 'existingKey',
    api_secret: 'existingSecret',
  })
  renderModal()

  await waitFor(() =>
    expect(
      screen.getByDisplayValue('existingKey-existingSecret'),
    ).toBeInTheDocument(),
  )
  expect(
    screen.getByText(/An API key associated to your account is already/),
  ).toBeInTheDocument()
})

test('internal users see a Delete button for pre-existing credentials', async () => {
  getUserApiKey.mockResolvedValue({
    api_key: 'existingKey',
    api_secret: 'existingSecret',
  })
  global.config.isAnInternalUser = true
  renderModal()

  await waitFor(() => screen.getByText('Delete'))
  expect(screen.getByText('Delete')).toBeInTheDocument()
})

test('reset password link only shows when the user has a password, and triggers the action', async () => {
  const {rerender} = renderModal()
  await waitFor(() => screen.getByText('Reset password'))
  fireEvent.click(screen.getByText('Reset password'))
  expect(ModalsActions.openResetPassword).toHaveBeenCalledTimes(1)

  rerender(
    <ApplicationWrapperContext.Provider
      value={{
        userInfo: {
          ...baseUserInfo(),
          user: {...baseUserInfo().user, has_password: false},
        },
        setUserInfo: jest.fn(),
        logout: jest.fn(),
      }}
    >
      <PreferencesModal />
    </ApplicationWrapperContext.Provider>,
  )
  expect(screen.queryByText('Reset password')).not.toBeInTheDocument()
})

test('clicking Logout calls the context logout function', async () => {
  const logout = jest.fn()
  renderModal({logout})
  await waitFor(() => screen.getByText('Logout'))

  fireEvent.click(screen.getByText('Logout'))
  expect(logout).toHaveBeenCalledTimes(1)
})

test('shows the connected user picture when metadata has an oauth avatar', async () => {
  const userInfo = {
    ...baseUserInfo(),
    metadata: {oauth_provider: 'google', google_picture: 'pic.png'},
  }
  const {container} = renderModal({userInfo})
  await waitFor(() => screen.getByText('John Doe'))
  expect(container.querySelector('img')).toHaveAttribute('src', 'pic.png')
})

test('modifying the user name calls modifyUserInfo and updates the context', async () => {
  modifyUserInfo.mockResolvedValue()
  const setUserInfo = jest.fn()
  renderModal({setUserInfo})

  await waitFor(() => screen.getByText('John Doe'))
  fireEvent.click(screen.getByText('John Doe').nextSibling)

  const [firstNameInput, lastNameInput] = screen.getAllByRole('textbox')
  fireEvent.change(firstNameInput, {target: {value: 'Jane'}})
  fireEvent.change(lastNameInput, {target: {value: 'Roe'}})

  fireEvent.click(screen.getByText('Confirm'))

  expect(modifyUserInfo).toHaveBeenCalledWith('Jane', 'Roe')
  expect(setUserInfo).toHaveBeenCalled()
})

test('canceling the name edit restores the original values without calling the API', async () => {
  renderModal()
  await waitFor(() => screen.getByText('John Doe'))
  fireEvent.click(screen.getByText('John Doe').nextSibling)

  const [firstNameInput] = screen.getAllByRole('textbox')
  fireEvent.change(firstNameInput, {target: {value: 'Changed'}})

  const buttons = screen.getAllByRole('button')
  const cancelIconButton = buttons[buttons.length - 1]
  fireEvent.click(cancelIconButton)

  expect(screen.getByText('John Doe')).toBeInTheDocument()
  expect(modifyUserInfo).not.toHaveBeenCalled()
})

test('the confirm button is disabled while first or last name is empty', async () => {
  renderModal()
  await waitFor(() => screen.getByText('John Doe'))
  fireEvent.click(screen.getByText('John Doe').nextSibling)

  const [firstNameInput] = screen.getAllByRole('textbox')
  fireEvent.change(firstNameInput, {target: {value: ''}})

  expect(screen.getByText('Confirm')).toBeDisabled()
})

test('pressing Enter in the name field submits the change', async () => {
  modifyUserInfo.mockResolvedValue()
  renderModal()
  await waitFor(() => screen.getByText('John Doe'))
  fireEvent.click(screen.getByText('John Doe').nextSibling)

  const [firstNameInput] = screen.getAllByRole('textbox')
  fireEvent.keyUp(firstNameInput, {key: 'Enter'})

  expect(modifyUserInfo).toHaveBeenCalled()
})

test('renders the Google Drive switch when enabled and toggles it off', async () => {
  global.config.googleDriveEnabled = true
  const service = {id: 5, email: 'me@drive.com', is_default: true}
  UserStore.getDefaultConnectedService.mockReturnValue(service)
  connectedServicesGDrive.mockResolvedValue({
    connected_service: {...service, disabled_at: '2024'},
  })
  UserStore.updateConnectedService.mockReturnValue([
    {...service, disabled_at: '2024', is_default: true},
  ])

  const userInfo = {...baseUserInfo(), connected_services: [service]}
  renderModal({userInfo})

  await waitFor(() =>
    expect(screen.getByText(/Connected to Google Drive/)).toBeInTheDocument(),
  )

  const switchInput = document.querySelector('input[name="onoffswitch"]')
  fireEvent.click(switchInput)

  await waitFor(() => expect(connectedServicesGDrive).toHaveBeenCalledWith(5))
})

test('turning the Google Drive switch on opens the auth popup', async () => {
  global.config.googleDriveEnabled = true
  UserStore.getDefaultConnectedService.mockReturnValue(undefined)
  const focusMock = jest.fn()
  window.open = jest.fn().mockReturnValue({closed: false, focus: focusMock})

  renderModal()

  await waitFor(() =>
    expect(
      screen.getByText('Allow Matecat to access your files on Google Drive'),
    ).toBeInTheDocument(),
  )

  const switchInput = document.querySelector('input[name="onoffswitch"]')
  fireEvent.click(switchInput)

  expect(window.open).toHaveBeenCalledWith(
    'https://gdrive.example',
    'name',
    'height=600,width=900',
  )
})

test('an API failure while fetching the key leaves credentials null', async () => {
  getUserApiKey.mockRejectedValue(new Error('boom'))
  renderModal()

  await waitFor(() =>
    expect(
      screen.getByText(/There is no API key associated to your account/),
    ).toBeInTheDocument(),
  )
})

describe('communication email', () => {
  const openEditor = async () => {
    fireEvent.click(await screen.findByTestId('communication-email-edit'))
    return screen.getByRole('textbox')
  }

  const withCommunicationEmail = (value) => {
    const userInfo = baseUserInfo()
    userInfo.user.communication_email = value
    return userInfo
  }

  test('shows the saved communication email', async () => {
    renderModal()
    await waitFor(() =>
      expect(screen.getByTestId('communication-email-value')).toHaveTextContent(
        'news@doe.com',
      ),
    )
    expect(screen.getByText('Communication email')).toBeInTheDocument()
  })

  test('falls back to the login email, in grey, when the address is null', async () => {
    renderModal({userInfo: withCommunicationEmail(null)})
    const value = await screen.findByTestId('communication-email-value')

    expect(value).toHaveTextContent('john@doe.com')
    expect(value).toHaveClass('grey-txt')
  })

  test('falls back to the login email when the profile predates the field', async () => {
    const userInfo = baseUserInfo()
    delete userInfo.user.communication_email
    renderModal({userInfo})

    expect(
      await screen.findByTestId('communication-email-value'),
    ).toHaveTextContent('john@doe.com')
  })

  test('a chosen address is not greyed out', async () => {
    renderModal()

    expect(
      await screen.findByTestId('communication-email-value'),
    ).not.toHaveClass('grey-txt')
  })

  test('the editor shows the login email as placeholder when nothing is set', async () => {
    renderModal({userInfo: withCommunicationEmail(null)})
    const input = await openEditor()

    expect(input).toHaveValue('')
    expect(input).toHaveAttribute('placeholder', 'john@doe.com')
  })

  test('confirm is disabled while the save is in flight', async () => {
    updateCommunicationEmail.mockReturnValue(new Promise(() => {}))
    renderModal()
    await openEditor()

    fireEvent.click(screen.getByText('Confirm'))

    await waitFor(() => expect(screen.getByText('Confirm')).toBeDisabled())
    fireEvent.click(screen.getByText('Confirm'))
    expect(updateCommunicationEmail).toHaveBeenCalledTimes(1)
  })

  test('the edit icon opens an email input pre-filled and focused', async () => {
    renderModal()
    const input = await openEditor()

    expect(input).toHaveAttribute('type', 'email')
    expect(input).toHaveValue('news@doe.com')
    expect(input).toHaveFocus()
  })

  test('an invalid address shows an error and disables Confirm', async () => {
    renderModal()
    const input = await openEditor()

    fireEvent.change(input, {target: {value: 'not-an-email'}})

    expect(screen.getByText('Insert a valid email address')).toBeInTheDocument()
    expect(screen.getByText('Confirm')).toBeDisabled()
    fireEvent.keyUp(input, {key: 'Enter'})
    expect(updateCommunicationEmail).not.toHaveBeenCalled()
  })

  test('confirm saves the trimmed address and updates the context', async () => {
    updateCommunicationEmail.mockResolvedValue({
      uid: 1,
      email: 'john@doe.com',
      communication_email: 'jane@roe.com',
    })
    const setUserInfo = jest.fn()
    renderModal({setUserInfo})
    const input = await openEditor()

    fireEvent.change(input, {target: {value: '  jane@roe.com  '}})
    fireEvent.click(screen.getByText('Confirm'))

    expect(updateCommunicationEmail).toHaveBeenCalledWith('jane@roe.com')
    await waitFor(() => expect(setUserInfo).toHaveBeenCalled())

    const updater = setUserInfo.mock.calls[0][0]
    expect(updater(baseUserInfo()).user).toEqual({
      ...baseUserInfo().user,
      communication_email: 'jane@roe.com',
    })
    await waitFor(() =>
      expect(screen.queryByRole('textbox')).not.toBeInTheDocument(),
    )
  })

  test('clearing the field sends null', async () => {
    updateCommunicationEmail.mockResolvedValue({
      uid: 1,
      email: 'john@doe.com',
      communication_email: null,
    })
    const setUserInfo = jest.fn()
    renderModal({setUserInfo})
    const input = await openEditor()

    fireEvent.change(input, {target: {value: '   '}})
    expect(screen.getByText('Confirm')).toBeEnabled()
    fireEvent.click(screen.getByText('Confirm'))

    expect(updateCommunicationEmail).toHaveBeenCalledWith(null)
    await waitFor(() => expect(setUserInfo).toHaveBeenCalled())
    const updater = setUserInfo.mock.calls[0][0]
    expect(updater(baseUserInfo()).user.communication_email).toBeNull()
  })

  test('a server error is shown and the editor stays open', async () => {
    updateCommunicationEmail.mockRejectedValue(
      new Error('Invalid communication email'),
    )
    const setUserInfo = jest.fn()
    renderModal({setUserInfo})
    const input = await openEditor()

    fireEvent.change(input, {target: {value: 'jane@roe.com'}})
    fireEvent.click(screen.getByText('Confirm'))

    expect(
      await screen.findByText('Invalid communication email'),
    ).toBeInTheDocument()
    expect(screen.getByRole('textbox')).toHaveValue('jane@roe.com')
    expect(setUserInfo).not.toHaveBeenCalled()

    fireEvent.change(screen.getByRole('textbox'), {
      target: {value: 'jane@roe.co'},
    })
    expect(
      screen.queryByText('Invalid communication email'),
    ).not.toBeInTheDocument()
  })

  test('cancel restores the saved value without calling the API', async () => {
    renderModal()
    const input = await openEditor()

    fireEvent.change(input, {target: {value: 'changed@doe.com'}})
    fireEvent.click(
      screen.getByRole('button', {name: 'Cancel communication email edit'}),
    )

    expect(screen.getByTestId('communication-email-value')).toHaveTextContent(
      'news@doe.com',
    )
    expect(updateCommunicationEmail).not.toHaveBeenCalled()

    fireEvent.click(screen.getByTestId('communication-email-edit'))
    expect(screen.getByRole('textbox')).toHaveValue('news@doe.com')
  })

  test('pressing Enter submits a valid address', async () => {
    updateCommunicationEmail.mockResolvedValue({
      uid: 1,
      communication_email: 'news@doe.com',
    })
    renderModal()
    const input = await openEditor()

    fireEvent.keyUp(input, {key: 'Enter'})

    expect(updateCommunicationEmail).toHaveBeenCalledWith('news@doe.com')
    await waitFor(() =>
      expect(screen.queryByRole('textbox')).not.toBeInTheDocument(),
    )
  })
})
