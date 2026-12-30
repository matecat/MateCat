import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import {IssueBanner} from './IssueBanner'
import {ISSUE_MESSAGE} from './hooks/useIssueMessage'
import ModalsActions from '../../../actions/ModalsActions'
import ShortCutsModal from '../../modals/ShortCutsModal'

jest.mock('../../../actions/ModalsActions', () => ({
  showModalComponent: jest.fn(),
}))
jest.mock('../../modals/ShortCutsModal', () => () => null)

test('renders nothing without a message', () => {
  render(<IssueBanner message={null} />)
  expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  expect(screen.queryByRole('status')).not.toBeInTheDocument()
})

test('asks for an issue before approving, with the shortcut', () => {
  render(<IssueBanner message={ISSUE_MESSAGE.MANDATORY} />)
  expect(screen.getByRole('alert')).toHaveTextContent(
    'You must add an issue from the list below before approving this segment.',
  )
  expect(screen.getByRole('link', {name: /^Shortcut: /})).toBeInTheDocument()
})

test('opens the shortcuts modal from the shortcut link', () => {
  render(<IssueBanner message={ISSUE_MESSAGE.MANDATORY} />)
  fireEvent.click(screen.getByRole('link', {name: /^Shortcut: /}))
  expect(ModalsActions.showModalComponent).toHaveBeenCalledWith(
    ShortCutsModal,
    null,
    'Shortcuts',
  )
})

test('tells the reviewer the next issue goes on the selected text', () => {
  render(<IssueBanner message={ISSUE_MESSAGE.SELECTION} />)
  expect(screen.getByRole('status')).toHaveTextContent(
    'Select an issue from the list below to associate it to the selected text.',
  )
})
