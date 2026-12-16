import React, {useContext} from 'react'
import {render, screen} from '@testing-library/react'
import {ReviewIssuesContext} from './ReviewIssuesContext'

const Consumer = () => {
  const value = useContext(ReviewIssuesContext)
  return <span data-testid="value">{JSON.stringify(value)}</span>
}

test('defaults to an empty object outside a panel', () => {
  render(<Consumer />)
  expect(screen.getByTestId('value')).toHaveTextContent('{}')
})

test('hands the provided value to the panel content', () => {
  render(
    <ReviewIssuesContext.Provider value={{lastAddedIssueId: 7}}>
      <Consumer />
    </ReviewIssuesContext.Provider>,
  )
  expect(screen.getByTestId('value')).toHaveTextContent(
    '{"lastAddedIssueId":7}',
  )
})
