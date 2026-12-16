import React from 'react'
import {fireEvent, render, renderHook, screen} from '@testing-library/react'
import {IssueList} from './IssueList'
import {ReviewIssuesContext} from '../ReviewIssuesContext'
import {useIssueCategories} from '../hooks/useIssueCategories'
import {
  flatCategoriesWithSubcategories,
  makeIssue,
  nestedCategoriesWithSubcategories,
  setConfig,
} from '../../../../../mocks/reviewIssuesMock'

jest.mock('./IssueCard', () => ({
  IssueCard: ({issue}) => <div data-testid="issue">{issue.id}</div>,
}))

const renderList = (issues, context = {}) => {
  const categories = renderHook(() => useIssueCategories()).result.current
  const value = {
    segment: {sid: '100'},
    categories,
    setEditingIssueId: jest.fn(),
    ...context,
  }
  const utils = render(
    <ReviewIssuesContext.Provider value={value}>
      <IssueList issues={issues} />
    </ReviewIssuesContext.Provider>,
  )
  return {
    ...utils,
    value,
    rerenderWith: (extra) =>
      utils.rerender(
        <ReviewIssuesContext.Provider value={{...value, ...extra}}>
          <IssueList issues={issues} />
        </ReviewIssuesContext.Provider>,
      ),
  }
}

const shownIds = () =>
  screen.queryAllByTestId('issue').map((el) => el.textContent)

const issues = [
  makeIssue({id: 1, created_at: '2026-01-01'}),
  makeIssue({id: 2, created_at: '2026-01-03'}),
  makeIssue({id: 3, created_at: '2026-01-02', revision_number: 2}),
]

test('without a second revision lists every issue, newest first', () => {
  setConfig()
  renderList(issues)
  expect(screen.queryByRole('radio')).not.toBeInTheDocument()
  expect(shownIds()).toEqual(['2', '3', '1'])
})

test('groups the issues by parent category when the model has subcategories', () => {
  setConfig({
    lqa_flat_categories: flatCategoriesWithSubcategories,
    lqa_nested_categories: {categories: nestedCategoriesWithSubcategories},
  })
  renderList([
    makeIssue({id: 1, id_category: '11'}),
    makeIssue({id: 2, id_category: '2'}),
  ])
  expect(screen.getByText('Accuracy')).toBeInTheDocument()
  expect(screen.getByText('Fluency')).toBeInTheDocument()
})

describe('with a second revision', () => {
  test('splits the issues in R1 and R2 tabs, opening the current revision', () => {
    setConfig({secondRevisionsCount: 1, revisionNumber: 2})
    renderList(issues)

    expect(screen.getByLabelText('R1 issues (2)')).not.toBeChecked()
    expect(screen.getByLabelText('R2 issues (1)')).toBeChecked()
    expect(shownIds()).toEqual(['3'])

    fireEvent.click(screen.getByLabelText('R1 issues (2)'))
    expect(shownIds()).toEqual(['2', '1'])
  })

  test('closes the open edit when the tab changes', () => {
    setConfig({secondRevisionsCount: 1, revisionNumber: 1})
    const {value} = renderList(issues, {editingIssueId: 1})
    fireEvent.click(screen.getByLabelText('R2 issues (1)'))
    expect(value.setEditingIssueId).toHaveBeenCalledWith(undefined)
  })

  test('says so when a tab has no issues', () => {
    setConfig({secondRevisionsCount: 1, revisionNumber: 1})
    renderList([makeIssue()])
    fireEvent.click(screen.getByLabelText('R2 issues (0)'))
    expect(screen.getByText('No issues in this revision.')).toBeInTheDocument()
  })

  test('shows the current revision when an issue is filed', () => {
    setConfig({secondRevisionsCount: 1, revisionNumber: 2})
    const {rerenderWith} = renderList([makeIssue()])
    expect(shownIds()).toEqual(['1'])

    rerenderWith({lastAddedIssueId: 9})
    expect(screen.getByLabelText('R2 issues (0)')).toBeChecked()
  })
})

test('colours the active tab after its revision', () => {
  setConfig({secondRevisionsCount: 1, revisionNumber: 1})
  const {container} = renderList([makeIssue()])
  // eslint-disable-next-line testing-library/no-container, testing-library/no-node-access
  const tabs = container.querySelector('.tabs')
  expect(tabs).toHaveClass('tabsR1')
  expect(tabs).not.toHaveClass('tabsR2')

  fireEvent.click(screen.getByLabelText('R2 issues (0)'))
  expect(tabs).toHaveClass('tabsR2')
})
