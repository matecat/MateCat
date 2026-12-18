import React from 'react'
import {render, screen, fireEvent} from '@testing-library/react'
import {FORCE_ACTIONS, ForcedActionModal} from './ForcedActionModal'

describe('ForcedActionModal', () => {
  afterEach(() => jest.restoreAllMocks())

  it('renders the disconnect message when action is DISCONNECT', () => {
    render(<ForcedActionModal action={FORCE_ACTIONS.DISCONNECT} />)
    expect(
      screen.getByRole('heading', {name: 'Please sign in again'}),
    ).toBeInTheDocument()
    expect(
      screen.getByText(
        'Your session has expired. Sign in again to keep working.',
      ),
    ).toBeInTheDocument()
    expect(screen.getByRole('button', {name: 'Sign in'})).toBeInTheDocument()
  })

  it('renders the reload message by default', () => {
    render(<ForcedActionModal />)
    expect(screen.getByText('Update required')).toBeInTheDocument()
    expect(screen.getByText('Refresh page')).toBeInTheDocument()
  })

  it('does not throw when the disconnect sign in button is clicked', () => {
    jest.spyOn(console, 'error').mockImplementation(() => {})
    render(<ForcedActionModal action={FORCE_ACTIONS.DISCONNECT} />)
    expect(() =>
      fireEvent.click(screen.getByRole('button', {name: 'Sign in'})),
    ).not.toThrow()
  })

  it('renders nothing for an unknown action', () => {
    const {container} = render(<ForcedActionModal action="unknown" />)
    expect(container).toBeEmptyDOMElement()
  })

  it('does not throw when the refresh button is clicked', () => {
    jest.spyOn(console, 'error').mockImplementation(() => {})
    render(<ForcedActionModal action={FORCE_ACTIONS.RELOAD} />)
    expect(() =>
      fireEvent.click(screen.getByText('Refresh page')),
    ).not.toThrow()
  })
})
