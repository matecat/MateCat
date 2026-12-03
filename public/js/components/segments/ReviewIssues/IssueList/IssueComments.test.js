import React, {useState} from 'react'
import {fireEvent, render, screen, waitFor} from '@testing-library/react'
import {IssueComments as IssueCommentsView} from './IssueComments'
import SegmentActions from '../../../../actions/SegmentActions'
import CommonUtils from '../../../../utils/commonUtils'
import {makeIssue} from '../../../../../mocks/reviewIssuesMock'

jest.mock('../../../../actions/SegmentActions', () => ({
  submitIssueComment: jest.fn(),
}))
jest.mock('../../../../utils/commonUtils', () => ({
  genericErrorAlertMessage: jest.fn(),
}))

// Holds the draft and the pending send as IssueCard does
const IssueComments = (props) => {
  const [draft, setDraft] = useState('')
  const [isSending, setIsSending] = useState(false)
  return (
    <IssueCommentsView
      {...props}
      draft={draft}
      onDraftChange={setDraft}
      isSending={isSending}
      onSendingChange={setIsSending}
    />
  )
}

const comments = [
  {id: 1, source_page: 1, create_date: '2026-01-01 10:00:00', comment: 'First'},
  {
    id: 2,
    source_page: 2,
    create_date: '2026-01-02 10:00:00',
    comment: 'Second',
  },
  {id: 3, source_page: 3, create_date: '2026-01-03 10:00:00', comment: 'Third'},
  {
    id: 4,
    source_page: 9,
    create_date: '2026-01-04 10:00:00',
    comment: 'Hidden',
  },
]

const typeAndSubmit = (text) => {
  const input = screen.getByPlaceholderText('Add a comment + press Enter')
  fireEvent.change(input, {target: {value: text}})
  fireEvent.submit(screen.getByTestId('issue-comment-form'))
  return input
}

test('shows the selected text', () => {
  render(<IssueComments sid="100" issue={makeIssue({target_text: 'cat'})} />)
  expect(screen.getByText('Selected text:')).toBeInTheDocument()
  expect(screen.getByText(/cat$/)).toBeInTheDocument()
})

test('lists comments newest first, by known source page only', () => {
  render(<IssueComments sid="100" issue={makeIssue({comments})} />)
  const items = screen.getAllByRole('listitem')
  expect(items).toHaveLength(3)
  expect(items[0]).toHaveTextContent('Reviewer')
  expect(items[0]).toHaveTextContent('Third')
  expect(items[2]).toHaveTextContent('Translator')
  expect(items[2]).toHaveTextContent('First')
  expect(screen.queryByText(/Hidden/)).not.toBeInTheDocument()
})

test('renders no list without comments', () => {
  render(<IssueComments sid="100" issue={makeIssue()} />)
  expect(screen.queryByRole('list')).not.toBeInTheDocument()
})

test('focuses the input when asked to', () => {
  render(<IssueComments sid="100" issue={makeIssue()} autoFocus />)
  expect(
    screen.getByPlaceholderText('Add a comment + press Enter'),
  ).toHaveFocus()
})

test('sends the trimmed comment and clears the input', async () => {
  SegmentActions.submitIssueComment.mockResolvedValue({})
  render(<IssueComments sid="100" issue={makeIssue({id: 9})} />)

  const input = typeAndSubmit('  Looks wrong  ')

  expect(SegmentActions.submitIssueComment).toHaveBeenCalledWith('100', 9, {
    message: 'Looks wrong',
  })
  await waitFor(() => expect(input).toHaveValue(''))
})

test('keeps text typed while the previous comment was being sent', async () => {
  let resolveSend
  SegmentActions.submitIssueComment.mockReturnValue(
    new Promise((resolve) => {
      resolveSend = resolve
    }),
  )
  render(<IssueComments sid="100" issue={makeIssue()} />)

  const input = typeAndSubmit('First')
  expect(input).toHaveAttribute('readonly')
  fireEvent.change(input, {target: {value: 'Second'}})

  resolveSend({})
  await waitFor(() => expect(input).not.toHaveAttribute('readonly'))
  expect(input).toHaveValue('Second')
})

test('does not send an empty comment', () => {
  render(<IssueComments sid="100" issue={makeIssue()} />)
  typeAndSubmit('   ')
  expect(SegmentActions.submitIssueComment).not.toHaveBeenCalled()
})

test('keeps the text and alerts when sending fails', async () => {
  SegmentActions.submitIssueComment.mockRejectedValue(new Error('nope'))
  render(<IssueComments sid="100" issue={makeIssue()} />)

  const input = typeAndSubmit('Looks wrong')

  await waitFor(() =>
    expect(CommonUtils.genericErrorAlertMessage).toHaveBeenCalled(),
  )
  expect(input).toHaveValue('Looks wrong')
})
