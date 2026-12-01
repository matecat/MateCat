import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import {DatePicker} from './DatePicker'

const monthLabel = (date) =>
  date.toLocaleDateString(undefined, {month: 'long', year: 'numeric'})

const openCalendar = () => fireEvent.click(screen.getByRole('textbox'))

const headerMonth = () =>
  document.querySelector('#datepicker-portal .datepicker-month').textContent

afterEach(() => {
  document.getElementById('datepicker-portal')?.remove()
})

describe('DatePicker', () => {
  test('renders the input with the selected date', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    expect(screen.getByRole('textbox')).toHaveValue('08/15/2026')
  })

  test('opens the calendar inside the datepicker portal', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    expect(document.getElementById('datepicker-portal')).toBeNull()

    openCalendar()

    const portal = document.getElementById('datepicker-portal')
    expect(portal).not.toBeNull()
    expect(portal.querySelector('.react-datepicker')).not.toBeNull()
  })

  test('shows the month of the selected date in the header', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    openCalendar()
    expect(headerMonth()).toBe(monthLabel(new Date(2026, 7, 1)))
  })

  test('moves to the next and the previous month', () => {
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={jest.fn()} />)
    openCalendar()

    const portal = document.getElementById('datepicker-portal')
    fireEvent.click(portal.querySelector('.datepicker-header-next-month'))
    expect(headerMonth()).toBe(monthLabel(new Date(2026, 8, 1)))

    fireEvent.click(portal.querySelector('.datepicker-header-prev-month'))
    fireEvent.click(portal.querySelector('.datepicker-header-prev-month'))
    expect(headerMonth()).toBe(monthLabel(new Date(2026, 6, 1)))
  })

  test('calls onChange with the picked day', () => {
    const onChange = jest.fn()
    render(<DatePicker selected={new Date(2026, 7, 15)} onChange={onChange} />)
    openCalendar()

    const portal = document.getElementById('datepicker-portal')
    fireEvent.click(
      portal.querySelector(
        '.react-datepicker__day--020:not(.react-datepicker__day--outside-month)',
      ),
    )

    expect(onChange).toHaveBeenCalledTimes(1)
    const picked = onChange.mock.calls[0][0]
    expect(picked).toBeInstanceOf(Date)
    expect(picked.getFullYear()).toBe(2026)
    expect(picked.getMonth()).toBe(7)
    expect(picked.getDate()).toBe(20)
  })
})
