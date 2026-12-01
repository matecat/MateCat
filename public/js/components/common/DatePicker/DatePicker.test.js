import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import {DatePicker} from './DatePicker'

const monthLabel = (date) =>
  date.toLocaleDateString(undefined, {month: 'long', year: 'numeric'})

const openCalendar = () => fireEvent.click(screen.getByRole('textbox'))

const headerMonth = (date) =>
  screen.getByText(monthLabel(date), {selector: 'span.datepicker-month'})

describe('DatePicker', () => {
  test('renders the input with the selected date', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    expect(screen.getByRole('textbox')).toHaveValue('08/15/2026')
  })

  test('opens the calendar in a portal outside the component tree', () => {
    const {container} = render(
      <DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />,
    )
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()

    openCalendar()

    const calendar = screen.getByRole('dialog')
    expect(calendar).toBeInTheDocument()
    expect(container).not.toContainElement(calendar)
  })

  test('shows the month of the selected date in the header', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    openCalendar()
    expect(headerMonth(new Date(2026, 7, 1))).toBeInTheDocument()
  })

  test('moves to the next and the previous month', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    openCalendar()

    fireEvent.click(screen.getByRole('button', {name: 'Next month'}))
    expect(headerMonth(new Date(2026, 8, 1))).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', {name: 'Previous month'}))
    fireEvent.click(screen.getByRole('button', {name: 'Previous month'}))
    expect(headerMonth(new Date(2026, 6, 1))).toBeInTheDocument()
  })

  test('calls onChange with the picked day', () => {
    const onChange = jest.fn()
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={onChange} />)
    openCalendar()

    fireEvent.click(screen.getByRole('gridcell', {name: /August 20th, 2026/}))

    expect(onChange).toHaveBeenCalledTimes(1)
    const picked = onChange.mock.calls[0][0]
    expect(picked).toBeInstanceOf(Date)
    expect(picked.getFullYear()).toBe(2026)
    expect(picked.getMonth()).toBe(7)
    expect(picked.getDate()).toBe(20)
  })
})
