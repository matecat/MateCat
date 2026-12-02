import React from 'react'
import {
  act,
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from '@testing-library/react'
import {renderHook} from '@testing-library/react'
import {IssueForm} from './IssueForm'
import {ReviewIssuesContext} from '../ReviewIssuesContext'
import {useIssueCategories} from '../hooks/useIssueCategories'
import {sendSegmentVersionIssue} from '../../../../api/sendSegmentVersionIssue'
import {editSegmentIssue} from '../../../../api/editSegmentIssue/editSegmentIssue'
import {
  flatCategoriesWithSubcategories,
  makeIssue,
  nestedCategoriesWithSubcategories,
  setConfig,
} from '../../../../../mocks/reviewIssuesMock'

jest.mock('../../../../actions/SegmentActions', () => ({
  getSegmentVersionsIssues: jest.fn(),
  setFocusOnEditArea: jest.fn(),
}))
jest.mock('../../../../actions/CatToolActions', () => ({
  reloadQualityReport: jest.fn(),
}))
jest.mock('../../../../api/setTranslation', () => ({setTranslation: jest.fn()}))
jest.mock('../../../../api/sendSegmentVersionIssue', () => ({
  sendSegmentVersionIssue: jest.fn(),
}))
jest.mock('../../../../api/editSegmentIssue/editSegmentIssue', () => ({
  editSegmentIssue: jest.fn(),
}))

const segment = {sid: '100', status: 'APPROVED', revision_number: 1}

const renderForm = (props = {}, context = {}) => {
  const categories = renderHook(() => useIssueCategories()).result.current
  return render(
    <ReviewIssuesContext.Provider
      value={{segment, version: 2, selection: null, categories, ...context}}
    >
      <IssueForm {...props} />
    </ReviewIssuesContext.Provider>,
  )
}

beforeEach(() => {
  setConfig()
  sendSegmentVersionIssue.mockResolvedValue({issue: {id: 77}})
  editSegmentIssue.mockResolvedValue({issue: {id: 1}})
})

test('lists every category with its severities, by code when it has one', () => {
  renderForm()
  const accuracy = screen.getByTestId('category-row-1')
  expect(within(accuracy).getByText('Accuracy')).toBeInTheDocument()
  expect(within(accuracy).getByRole('button', {name: 'MIN'})).toHaveAttribute(
    'title',
    'Minor',
  )
  expect(
    within(screen.getByTestId('category-row-2')).getByRole('button', {
      name: 'Maj',
    }),
  ).toBeInTheDocument()
})

test('files an issue when a severity is picked', async () => {
  const onSuccess = jest.fn()
  renderForm({onSuccess})

  fireEvent.click(
    within(screen.getByTestId('category-row-2')).getByRole('button', {
      name: 'Maj',
    }),
  )

  await waitFor(() => expect(onSuccess).toHaveBeenCalledWith(77))
  expect(sendSegmentVersionIssue).toHaveBeenCalledWith(
    expect.objectContaining({
      issueDetails: expect.objectContaining({
        id_category: '2',
        severity: 'Major',
        version: 2,
      }),
    }),
  )
})

test('groups subcategories under their parent', () => {
  setConfig({
    lqa_flat_categories: flatCategoriesWithSubcategories,
    lqa_nested_categories: {categories: nestedCategoriesWithSubcategories},
  })
  renderForm()
  expect(screen.getByText('Accuracy')).toBeInTheDocument()
  expect(screen.getByTestId('category-row-11')).toBeInTheDocument()
  expect(screen.getByTestId('category-row-12')).toBeInTheDocument()
  expect(screen.queryByTestId('category-row-1')).not.toBeInTheDocument()
  expect(screen.getByTestId('category-row-2')).toBeInTheDocument()
})

test('shows a dropdown instead of buttons past seven severities', () => {
  const severities = Array.from({length: 8}, (_, i) => ({label: `Level ${i}`}))
  setConfig({
    lqa_flat_categories: [{id: '1', label: 'Accuracy', id_parent: null}],
    lqa_nested_categories: {
      categories: [{id: '1', label: 'Accuracy', subcategories: [], severities}],
    },
  })
  renderForm()
  expect(screen.queryByRole('group')).not.toBeInTheDocument()
  expect(screen.getByTitle('Select severity')).toBeInTheDocument()
})

test('in edit, highlights the current severity and keeps the issue text range', async () => {
  const issue = makeIssue({
    id_category: '2',
    severity: 'Major',
    target_text: 'casa',
    start_node: 0,
    start_offset: 1,
    end_node: 0,
    end_offset: 5,
  })
  renderForm({editingIssue: issue}, {selection: {selected_string: 'other'}})

  const row = screen.getByTestId('category-row-2')
  expect(row).toHaveClass('rowHighlighted')
  expect(within(row).getByRole('button', {name: 'Maj'})).toHaveClass(
    'severityActive',
  )

  fireEvent.click(
    within(screen.getByTestId('category-row-1')).getByRole('button', {
      name: 'MIN',
    }),
  )
  await waitFor(() => expect(editSegmentIssue).toHaveBeenCalled())
  expect(editSegmentIssue).toHaveBeenCalledWith(
    expect.objectContaining({
      issueId: 1,
      issueDetails: expect.objectContaining({
        id_category: '1',
        target_text: 'casa',
        start_offset: 1,
        end_offset: 5,
      }),
    }),
  )
})

test('highlights the row picked from the keyboard', () => {
  renderForm({keyboardEnabled: true})
  act(() => {
    document.dispatchEvent(
      new KeyboardEvent('keydown', {
        code: 'ControlLeft',
        ctrlKey: true,
        altKey: true,
      }),
    )
  })
  expect(screen.getByTestId('category-row-1')).toHaveClass('rowHighlighted')
})
