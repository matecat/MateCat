import {fireEvent, render, screen, waitFor} from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import React from 'react'

import {UserMenu} from './UserMenu'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'
import userMock from '../../../mocks/userMock'
import TEXT_UTILS from '../../utils/textUtils'

const renderUserMenu = () =>
  render(
    <ApplicationWrapperContext.Provider
      value={{isUserLogged: true, userInfo: userMock}}
    >
      <UserMenu />
    </ApplicationWrapperContext.Provider>,
  )

afterEach(() => jest.restoreAllMocks())

test('The user menu toggle is the onboarding tour target', () => {
  renderUserMenu()

  expect(screen.getByRole('button')).toHaveAttribute(
    'data-onboarding',
    'user-menu',
  )
})

test('A truncated user email is shown in full in a tooltip on hover', async () => {
  jest.spyOn(TEXT_UTILS, 'isContentTextEllipsis').mockReturnValue(true)
  renderUserMenu()

  await userEvent.click(screen.getByRole('button'))
  const email = screen.getByText(userMock.user.email)
  expect(email).toHaveClass('user-email')

  fireEvent.mouseEnter(email.parentElement)

  await waitFor(() =>
    expect(screen.getAllByText(userMock.user.email)).toHaveLength(2),
  )
})

test('A user email that fits gets no tooltip on hover', async () => {
  jest.spyOn(TEXT_UTILS, 'isContentTextEllipsis').mockReturnValue(false)
  renderUserMenu()

  await userEvent.click(screen.getByRole('button'))
  const email = screen.getByText(userMock.user.email)

  fireEvent.mouseEnter(email.parentElement)
  await new Promise((resolve) => setTimeout(resolve, 300))

  expect(screen.getAllByText(userMock.user.email)).toHaveLength(1)
})
