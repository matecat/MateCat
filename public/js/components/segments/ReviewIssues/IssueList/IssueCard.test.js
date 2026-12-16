import React from 'react'
import {
  fireEvent,
  render,
  renderHook,
  screen,
  waitFor,
} from '@testing-library/react'
import {IssueCard} from './IssueCard'
import {ReviewIssuesContext} from '../ReviewIssuesContext'
import {ApplicationWrapperContext} from '../../../common/ApplicationWrapper/ApplicationWrapperContext'
import {useIssueCategories} from '../hooks/useIssueCategories'
import SegmentActions from '../../../../actions/SegmentActions'
import CommonUtils from '../../../../utils/commonUtils'
import {makeIssue, setConfig} from '../../../../../mocks/reviewIssuesMock'

jest.mock('../../../../actions/SegmentActions', () => ({
  submitIssueComment: jest.fn(),
  getSegmentVersionsIssues: jest.fn(),
  setFocusOnEditArea: jest.fn(),
}))
jest.mock('../../../../utils/commonUtils', () => ({
  genericErrorAlertMessage: jest.fn(),
}))
jest.mock('../IssueForm/IssueForm', () => ({
  IssueForm: () => <div data-testid="edit-form" />,
}))

const userInfo = {user: {uid: 5}, teams: []}

const renderCard = (issue = makeIssue(), context = {}) => {
  const categories = renderHook(() => useIssueCategories()).result.current
  const value = {
    segment: {sid: '100'},
    isReview: true,
    canAct: true,
    categories,
    editingIssueId: undefined,
    setEditingIssueId: jest.fn(),
    lastAddedIssueId: undefined,
    deleteIssue: jest.fn(),
    ...context,
  }
  const utils = render(
    <ApplicationWrapperContext.Provider value={{userInfo}}>
      <ReviewIssuesContext.Provider value={value}>
        <IssueCard issue={issue} />
      </ReviewIssuesContext.Provider>
    </ApplicationWrapperContext.Provider>,
  )
  return {...utils, value}
}

beforeEach(() => setConfig())

test('shows the category and the severity code', () => {
  renderCard()
  expect(screen.getByText('Accuracy')).toBeInTheDocument()
  expect(screen.getByText('MIN')).toHaveAttribute('title', 'Minor')
})

test('shows the stored category label when the category is not in the model', () => {
  renderCard(
    makeIssue({id_category: '99', category: 'Legacy', severity: 'Old'}),
  )
  expect(screen.getByText('Legacy')).toBeInTheDocument()
  expect(screen.getByText('Old')).toBeInTheDocument()
})

test('offers edit and delete only to who may manage the issue', () => {
  setConfig({ownerIsMe: false})
  renderCard(makeIssue({uid: 999}))
  expect(screen.getByTitle('Comments')).toBeInTheDocument()
  expect(screen.queryByTitle('Edit issue')).not.toBeInTheDocument()
  expect(screen.queryByTitle('Delete issue')).not.toBeInTheDocument()
})

test('does not let a reviewer manage an issue of a later revision', () => {
  renderCard(makeIssue({revision_number: 2}))
  expect(screen.queryByTitle('Edit issue')).not.toBeInTheDocument()
})

test('shows no actions on a locked segment', () => {
  renderCard(makeIssue(), {canAct: false})
  expect(screen.queryByTitle('Comments')).not.toBeInTheDocument()
})

test('toggles the edit form', () => {
  const {value, rerender} = renderCard()
  fireEvent.click(screen.getByTitle('Edit issue'))
  expect(value.setEditingIssueId).toHaveBeenCalledWith(1)

  rerender(
    <ApplicationWrapperContext.Provider value={{userInfo}}>
      <ReviewIssuesContext.Provider value={{...value, editingIssueId: 1}}>
        <IssueCard issue={makeIssue()} />
      </ReviewIssuesContext.Provider>
    </ApplicationWrapperContext.Provider>,
  )
  expect(screen.getByTestId('edit-form')).toBeInTheDocument()
  fireEvent.click(screen.getByTitle('Edit issue'))
  expect(value.setEditingIssueId).toHaveBeenLastCalledWith(undefined)
})

test('deletes through the panel', () => {
  const issue = makeIssue()
  const {value} = renderCard(issue)
  fireEvent.click(screen.getByTitle('Delete issue'))
  expect(value.deleteIssue).toHaveBeenCalledWith(issue)
})

test('opens the comments with the selected text and the comment history', () => {
  renderCard(
    makeIssue({
      target_text: 'casa',
      comments: [
        {
          id: 1,
          source_page: 1,
          comment: 'first',
          create_date: '2026-01-01 10:00:00',
        },
        {
          id: 2,
          source_page: 3,
          comment: 'second',
          create_date: '2026-01-02 10:00:00',
        },
      ],
    }),
  )
  fireEvent.click(screen.getByTitle('Comments'))

  expect(screen.getByText('casa')).toBeInTheDocument()
  const items = screen.getAllByRole('listitem')
  expect(items[0]).toHaveTextContent('Reviewer')
  expect(items[0]).toHaveTextContent('second')
  expect(items[1]).toHaveTextContent('Translator')
  expect(
    screen.getByPlaceholderText('Add a comment + press Enter'),
  ).toHaveFocus()
})

test('sends a comment and clears the input', async () => {
  SegmentActions.submitIssueComment.mockResolvedValue()
  renderCard()
  fireEvent.click(screen.getByTitle('Comments'))
  const input = screen.getByPlaceholderText('Add a comment + press Enter')

  fireEvent.change(input, {target: {value: '  wrong term  '}})
  fireEvent.submit(screen.getByTestId('issue-comment-form'))

  expect(SegmentActions.submitIssueComment).toHaveBeenCalledWith('100', 1, {
    message: 'wrong term',
  })
  await waitFor(() => expect(input).toHaveValue(''))
})

test('keeps an unsent comment when the comments close and open again', () => {
  renderCard()
  fireEvent.click(screen.getByTitle('Comments'))
  fireEvent.change(screen.getByPlaceholderText('Add a comment + press Enter'), {
    target: {value: 'half written'},
  })

  fireEvent.click(screen.getByTitle('Comments'))
  expect(
    screen.queryByPlaceholderText('Add a comment + press Enter'),
  ).not.toBeInTheDocument()

  fireEvent.click(screen.getByTitle('Comments'))
  expect(
    screen.getByPlaceholderText('Add a comment + press Enter'),
  ).toHaveValue('half written')
})

test('blocks a second send of a comment in flight after the comments reopen', async () => {
  let resolveSend
  SegmentActions.submitIssueComment.mockReturnValue(
    new Promise((resolve) => {
      resolveSend = resolve
    }),
  )
  renderCard()
  fireEvent.click(screen.getByTitle('Comments'))
  fireEvent.change(screen.getByPlaceholderText('Add a comment + press Enter'), {
    target: {value: 'wrong term'},
  })
  fireEvent.submit(screen.getByTestId('issue-comment-form'))

  fireEvent.click(screen.getByTitle('Comments'))
  fireEvent.click(screen.getByTitle('Comments'))
  const input = screen.getByPlaceholderText('Add a comment + press Enter')
  expect(input).toHaveAttribute('readonly')
  fireEvent.submit(screen.getByTestId('issue-comment-form'))
  expect(SegmentActions.submitIssueComment).toHaveBeenCalledTimes(1)

  resolveSend({})
  await waitFor(() => expect(input).toHaveValue(''))
  expect(input).not.toHaveAttribute('readonly')
})

test('does not send an empty comment, and reports a failed one', async () => {
  SegmentActions.submitIssueComment.mockRejectedValue(new Error())
  renderCard()
  fireEvent.click(screen.getByTitle('Comments'))
  const input = screen.getByPlaceholderText('Add a comment + press Enter')

  const form = screen.getByTestId('issue-comment-form')

  fireEvent.submit(form)
  expect(SegmentActions.submitIssueComment).not.toHaveBeenCalled()

  fireEvent.change(input, {target: {value: 'x'}})
  fireEvent.submit(form)
  await waitFor(() =>
    expect(CommonUtils.genericErrorAlertMessage).toHaveBeenCalled(),
  )
  expect(input).toHaveValue('x')
})

test('opens the comments of an issue just filed on selected text', () => {
  renderCard(makeIssue({target_text: 'casa'}), {lastAddedIssueId: 1})
  expect(screen.getByText('casa')).toBeInTheDocument()
  expect(
    screen.getByPlaceholderText('Add a comment + press Enter'),
  ).not.toHaveFocus()
})

test('keeps the comments closed for an issue just filed on the whole segment', () => {
  renderCard(makeIssue(), {lastAddedIssueId: 1})
  expect(
    screen.queryByPlaceholderText('Add a comment + press Enter'),
  ).not.toBeInTheDocument()
})

test('marks the button of the open comments or edit form as active', () => {
  const {value, rerender} = renderCard()
  expect(screen.getByTitle('Comments')).not.toHaveClass('actionActive')

  fireEvent.click(screen.getByTitle('Comments'))
  expect(screen.getByTitle('Comments')).toHaveClass('actionActive')

  rerender(
    <ApplicationWrapperContext.Provider value={{userInfo}}>
      <ReviewIssuesContext.Provider value={{...value, editingIssueId: 1}}>
        <IssueCard issue={makeIssue()} />
      </ReviewIssuesContext.Provider>
    </ApplicationWrapperContext.Provider>,
  )
  expect(screen.getByTitle('Edit issue')).toHaveClass('actionActive')
})
