import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import {CategoryRow} from './CategoryRow'

// Radix positions the dropdown with APIs jsdom does not implement
beforeAll(() => {
  global.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
  }
  Element.prototype.hasPointerCapture = () => false
  Element.prototype.setPointerCapture = () => {}
  Element.prototype.releasePointerCapture = () => {}
  Element.prototype.scrollIntoView = () => {}
})

const category = {
  id: 1,
  label: 'Accuracy',
  severities: [
    {label: 'Minor', code: 'MIN'},
    {label: 'Major', code: 'MAJ'},
  ],
}

test('shows the label and one button per severity', () => {
  render(<CategoryRow category={category} onSelectSeverity={jest.fn()} />)
  expect(screen.getByText('Accuracy')).toHaveAttribute('title', 'Accuracy')
  expect(screen.getByRole('button', {name: 'MIN'})).toHaveAttribute(
    'title',
    'Minor',
  )
  expect(screen.getByRole('button', {name: 'MAJ'})).toBeInTheDocument()
})

test('reports the picked severity', () => {
  const onSelectSeverity = jest.fn()
  render(
    <CategoryRow category={category} onSelectSeverity={onSelectSeverity} />,
  )
  fireEvent.click(screen.getByRole('button', {name: 'MAJ'}))
  expect(onSelectSeverity).toHaveBeenCalledWith(category, 'Major')
})

test('highlights the row and the severity picked from the keyboard', () => {
  render(
    <CategoryRow
      category={category}
      onSelectSeverity={jest.fn()}
      highlightedSeverityIndex={1}
    />,
  )
  expect(screen.getByTestId('category-row-1')).toHaveClass('rowHighlighted')
  expect(screen.getByRole('button', {name: 'MAJ'})).toHaveClass(
    'severityActive',
  )
  expect(screen.getByRole('button', {name: 'MIN'})).not.toHaveClass(
    'severityActive',
  )
})

test('disables the severities', () => {
  render(
    <CategoryRow category={category} onSelectSeverity={jest.fn()} disabled />,
  )
  expect(screen.getByRole('button', {name: 'MIN'})).toBeDisabled()
})

test('shows the full code or label of a single severity', () => {
  render(
    <CategoryRow
      category={{id: 2, label: 'Style', severities: [{label: 'Neutral'}]}}
      onSelectSeverity={jest.fn()}
    />,
  )
  expect(screen.getByRole('button', {name: 'Neutral'})).toBeInTheDocument()
})

test('renders no severity without severities', () => {
  render(
    <CategoryRow
      category={{id: 3, label: 'Other'}}
      onSelectSeverity={jest.fn()}
    />,
  )
  expect(screen.queryByRole('button')).not.toBeInTheDocument()
})

test('moves the severities into a dropdown beyond seven', async () => {
  const user = userEvent.setup()
  const onSelectSeverity = jest.fn()
  const many = {
    id: 4,
    label: 'Terminology',
    severities: Array.from({length: 8}, (_, index) => ({
      label: `Level ${index + 1}`,
    })),
  }
  render(<CategoryRow category={many} onSelectSeverity={onSelectSeverity} />)

  await user.click(screen.getByRole('button', {name: 'Select severity'}))
  expect(await screen.findByRole('menu')).toBeInTheDocument()
  await user.click(screen.getByText('Level 8'))

  expect(onSelectSeverity).toHaveBeenCalledWith(many, 'Level 8')
})
