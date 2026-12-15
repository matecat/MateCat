import React from 'react'
import {
  act,
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from '@testing-library/react'
import {ReviewIssuesPanel} from './ReviewIssuesPanel'
import {SegmentContext} from '../SegmentContext'
import {ApplicationWrapperContext} from '../../common/ApplicationWrapper/ApplicationWrapperContext'
import SegmentStore from '../../../stores/SegmentStore'
import SegmentConstants from '../../../constants/SegmentConstants'
import SegmentActions from '../../../actions/SegmentActions'
import CatToolActions from '../../../actions/CatToolActions'
import ModalsActions from '../../../actions/ModalsActions'
import SegmentUtils from '../../../utils/segmentUtils'
import {sendSegmentVersionIssue} from '../../../api/sendSegmentVersionIssue'
import {makeIssue, setConfig} from '../../../../mocks/reviewIssuesMock'

jest.mock('../../../stores/SegmentStore', () => {
  const {EventEmitter} = require('events')
  return new EventEmitter()
})
jest.mock('../../../constants/SegmentConstants', () => ({
  SHOW_ISSUE_MESSAGE: 'SHOW_ISSUE_MESSAGE',
}))
jest.mock('../../../actions/SegmentActions', () => ({
  closeSegmentIssuePanel: jest.fn(),
  unlockEditArea: jest.fn(),
  getSegmentVersionsIssues: jest.fn(),
  setFocusOnEditArea: jest.fn(),
  deleteIssue: jest.fn(),
}))
jest.mock('../../../actions/CatToolActions', () => ({
  reloadQualityReport: jest.fn(),
  addNotification: jest.fn(),
  removeAllNotifications: jest.fn(),
}))
jest.mock('../../../actions/ModalsActions', () => ({
  showModalComponent: jest.fn(),
}))
jest.mock('../../modals/ShortCutsModal', () => 'ShortCutsModal')
jest.mock('../../../utils/segmentUtils', () => ({
  isLockedSegment: jest.fn(() => false),
}))
jest.mock('../../../utils/shortcuts', () => ({
  Shortcuts: {
    shortCutsKeyType: 'standard',
    cattol: {
      events: {navigateIssues: {equivalent: {standard: 'Ctrl + Alt + Arrows'}}},
    },
  },
}))
jest.mock('../../../api/setTranslation', () => ({setTranslation: jest.fn()}))
jest.mock('../../../api/editSegmentIssue/editSegmentIssue', () => ({
  editSegmentIssue: jest.fn(),
}))
jest.mock('../../../api/sendSegmentVersionIssue', () => ({
  sendSegmentVersionIssue: jest.fn(),
}))

const removeSelection = jest.fn()

const makeSegment = (issues = [], overrides = {}) => ({
  sid: '100',
  status: 'APPROVED',
  revision_number: 1,
  versions: [{version_number: 3, issues}],
  ...overrides,
})

const renderPanel = (props = {}) =>
  render(
    <ApplicationWrapperContext.Provider
      value={{userInfo: {user: {uid: 5}, teams: []}}}
    >
      <SegmentContext.Provider value={{removeSelection}}>
        <ReviewIssuesPanel segment={makeSegment()} isReview {...props} />
      </SegmentContext.Provider>
    </ApplicationWrapperContext.Provider>,
  )

const showMessage = (type, sid = '100') =>
  act(() => {
    SegmentStore.emit(SegmentConstants.SHOW_ISSUE_MESSAGE, sid, type)
  })

beforeEach(() => {
  setConfig()
  SegmentUtils.isLockedSegment.mockReturnValue(false)
  sendSegmentVersionIssue.mockResolvedValue({issue: {id: 77}})
})

test('shows the form and no list on a segment without issues', () => {
  renderPanel()
  expect(screen.getByText('Add new issue')).toBeInTheDocument()
  expect(screen.queryByTestId(/issue-card-/)).not.toBeInTheDocument()
})

test('lists the issues of every version with their count', () => {
  renderPanel({
    segment: makeSegment([makeIssue({id: 1})], {
      versions: [
        {version_number: 3, issues: [makeIssue({id: 1})]},
        {version_number: 2, issues: [makeIssue({id: 2})]},
      ],
    }),
  })
  expect(screen.getByTestId('issue-card-1')).toBeInTheDocument()
  expect(screen.getByTestId('issue-card-2')).toBeInTheDocument()
  expect(screen.getByRole('heading', {name: /Issues/})).toHaveTextContent('2')
})

test('hides the form outside revise and on a locked segment', () => {
  const {unmount} = renderPanel({isReview: false})
  expect(screen.queryByText('Add new issue')).not.toBeInTheDocument()
  unmount()

  SegmentUtils.isLockedSegment.mockReturnValue(true)
  renderPanel()
  expect(screen.queryByText('Add new issue')).not.toBeInTheDocument()
})

test('shows the form on a locked segment the reviewer unlocked', () => {
  SegmentUtils.isLockedSegment.mockReturnValue(true)
  renderPanel({segment: makeSegment([], {unlocked: true})})
  expect(screen.getByText('Add new issue')).toBeInTheDocument()
})

test('closes the panel', () => {
  renderPanel()
  fireEvent.click(screen.getByTitle('Close'))
  expect(SegmentActions.closeSegmentIssuePanel).toHaveBeenCalledWith('100')
})

test('shows the mandatory issue message with a link to the shortcuts', () => {
  renderPanel()
  showMessage(1)

  const alert = screen.getByRole('alert')
  expect(alert).toHaveTextContent(
    'You must add an issue from the list below before approving this segment.',
  )
  fireEvent.click(within(alert).getByText('Shortcut: Ctrl + Alt + Arrows'))
  expect(ModalsActions.showModalComponent).toHaveBeenCalledWith(
    'ShortCutsModal',
    null,
    'Shortcuts',
  )
})

test('shows the selected text message only for its own segment', () => {
  renderPanel()
  showMessage(2, '200')
  expect(screen.queryByRole('status')).not.toBeInTheDocument()
  showMessage(2)
  expect(screen.getByRole('status')).toHaveTextContent(
    'Select an issue from the list below to associate it to the selected text.',
  )
})

test('filing an issue on the selected text clears the selection and the message', async () => {
  const selection = {
    selected_string: 'casa',
    start_node: 0,
    start_offset: 1,
    end_node: 0,
    end_offset: 5,
  }
  renderPanel({selection})
  showMessage(2)

  fireEvent.click(
    within(screen.getByTestId('category-row-1')).getByRole('button', {
      name: 'MIN',
    }),
  )

  await waitFor(() => expect(removeSelection).toHaveBeenCalled())
  expect(sendSegmentVersionIssue).toHaveBeenCalledWith(
    expect.objectContaining({
      issueDetails: expect.objectContaining({target_text: 'casa', version: 3}),
    }),
  )
  expect(SegmentActions.unlockEditArea).toHaveBeenCalledWith('100')
  expect(screen.queryByRole('status')).not.toBeInTheDocument()
})

test('hides a deleted issue at once and shows it again on Undo', () => {
  renderPanel({segment: makeSegment([makeIssue({id: 1})])})

  fireEvent.click(screen.getByTitle('Delete issue'))
  expect(screen.queryByTestId('issue-card-1')).not.toBeInTheDocument()

  const {text} = CatToolActions.addNotification.mock.calls[0][0]
  render(text)
  fireEvent.click(screen.getByText('Undo'))
  expect(screen.getByTestId('issue-card-1')).toBeInTheDocument()
})

test('only the edit form answers the keyboard while an issue is edited', () => {
  renderPanel({segment: makeSegment([makeIssue({id: 1, id_category: '2'})])})
  fireEvent.click(screen.getByTitle('Edit issue'))

  act(() => {
    document.dispatchEvent(
      new KeyboardEvent('keydown', {
        code: 'ControlLeft',
        ctrlKey: true,
        altKey: true,
      }),
    )
  })

  const newIssueRows = within(
    screen.getByRole('region', {name: 'Add new issue'}),
  ).getAllByTestId(/category-row-/)
  newIssueRows.forEach((row) => expect(row).not.toHaveClass('rowHighlighted'))
  const editRows = within(screen.getByTestId('issue-card-1')).getAllByTestId(
    /category-row-/,
  )
  expect(editRows[0]).toHaveClass('rowHighlighted')
})

test('clears the notifications when the panel closes, so a pending deletion runs', () => {
  jest.useFakeTimers()
  const {unmount} = renderPanel()
  unmount()
  act(() => jest.runAllTimers())
  expect(CatToolActions.removeAllNotifications).toHaveBeenCalled()
  jest.useRealTimers()
})
