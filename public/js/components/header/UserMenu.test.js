import {render, screen, within} from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import React from 'react'

import {UserMenu} from './UserMenu'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'
import userMock from '../../../mocks/userMock'

test('The user menu toggle is the onboarding tour target', () => {
  render(
    <ApplicationWrapperContext.Provider
      value={{isUserLogged: true, userInfo: userMock}}
    >
      <UserMenu />
    </ApplicationWrapperContext.Provider>,
  )

  expect(screen.getByRole('button')).toHaveAttribute(
    'data-onboarding',
    'user-menu',
  )
})

test('The user menu switches the colour theme', async () => {
  window.matchMedia = jest.fn(() => ({
    matches: false,
    addEventListener: jest.fn(),
    removeEventListener: jest.fn(),
  }))
  render(
    <ApplicationWrapperContext.Provider
      value={{isUserLogged: true, userInfo: userMock}}
    >
      <UserMenu />
    </ApplicationWrapperContext.Provider>,
  )

  await userEvent.click(screen.getByRole('button'))
  const group = await screen.findByRole('radiogroup', {name: 'Theme'})
  expect(within(group).getByRole('radio', {name: 'System'})).toBeChecked()

  await userEvent.click(within(group).getByRole('radio', {name: 'Dark'}))

  expect(document.documentElement.dataset.theme).toBe('dark')
  expect(window.localStorage.getItem('matecat-theme')).toBe('dark')

  window.localStorage.clear()
  delete document.documentElement.dataset.theme
})
