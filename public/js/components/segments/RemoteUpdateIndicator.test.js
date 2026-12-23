import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import RemoteUpdateIndicator, {relativeTime} from './RemoteUpdateIndicator'

const NOW = 1_800_000_000_000

const update = (change = {}, earlier = 0) => ({
  change: {
    by: 'user',
    name: 'Ann Smith',
    action: 'set_translation',
    at: NOW,
    status: null,
    translationChanged: false,
    notes: [],
    ...change,
  },
  earlier,
})

const button = () =>
  screen.getByRole('button', {name: 'Updated from another tab or user'})

const openTooltip = () => {
  fireEvent.click(button())
  return screen.getByRole('tooltip')
}

beforeEach(() => {
  jest.spyOn(Date, 'now').mockReturnValue(NOW)
})

afterEach(() => {
  jest.restoreAllMocks()
})

describe('RemoteUpdateIndicator', () => {
  it('names the button without aria-label, which the global CSS tooltip would turn into a second tooltip', () => {
    render(<RemoteUpdateIndicator update={update()} />)

    expect(button()).not.toHaveAttribute('aria-label')
  })

  it('opens the tooltip on click, and closes it on a second click', () => {
    render(<RemoteUpdateIndicator update={update()} />)
    expect(button()).toHaveAttribute('aria-expanded', 'false')
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()

    openTooltip()
    expect(button()).toHaveAttribute('aria-expanded', 'true')

    fireEvent.click(button())
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()
  })

  it('does not pass the click on to the segment it sits on', () => {
    const onSegmentClick = jest.fn()
    render(
      <div onClick={onSegmentClick} onMouseDown={onSegmentClick}>
        <RemoteUpdateIndicator update={update()} />
      </div>,
    )

    fireEvent.mouseDown(button())
    fireEvent.click(button())

    expect(onSegmentClick).not.toHaveBeenCalled()
  })

  it('shows the tooltip on hover and on focus, and hides it on Escape', () => {
    render(<RemoteUpdateIndicator update={update()} />)

    fireEvent.pointerEnter(button())
    expect(screen.getByRole('tooltip')).toBeInTheDocument()
    fireEvent.pointerLeave(button())
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()

    fireEvent.focus(button())
    expect(screen.getByRole('tooltip')).toBeInTheDocument()
    fireEvent.keyDown(button(), {key: 'Escape'})
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()
  })

  it('closes a clicked tooltip when the button loses focus or the page scrolls', () => {
    render(<RemoteUpdateIndicator update={update()} />)

    openTooltip()
    fireEvent.blur(button())
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()

    openTooltip()
    fireEvent.scroll(window)
    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()
  })

  it('closes a keyboard-focused tooltip when the page scrolls', () => {
    render(<RemoteUpdateIndicator update={update()} />)

    fireEvent.focus(button())
    expect(screen.getByRole('tooltip')).toBeInTheDocument()
    fireEvent.scroll(window)

    expect(screen.queryByRole('tooltip')).not.toBeInTheDocument()
  })

  it('tells who changed the status and the text, and when', () => {
    render(
      <RemoteUpdateIndicator
        update={update({
          status: {from: 'DRAFT', to: 'APPROVED2'},
          translationChanged: true,
          at: NOW - 2 * 60 * 1000,
        })}
      />,
    )

    const tooltip = openTooltip()

    expect(tooltip).toHaveTextContent('Updated by Ann Smith')
    expect(tooltip).toHaveTextContent('2 minutes ago')
    expect(tooltip).toHaveTextContent('Status: Draft → Approved 2')
    expect(tooltip).toHaveTextContent('Translation changed')
  })

  it.each([
    [{by: 'self'}, 'Updated by you in another tab'],
    [{by: 'other'}, 'Updated by another user'],
    [
      {by: 'user', action: 'replace_all'},
      'Updated by Ann Smith with replace all',
    ],
  ])('names the author of %j', (change, text) => {
    render(<RemoteUpdateIndicator update={update(change)} />)

    expect(openTooltip()).toHaveTextContent(text)
  })

  it('shows neither name nor time for a change read after a reconnect', () => {
    render(
      <RemoteUpdateIndicator
        update={update({
          by: 'offline',
          status: {from: 'NEW', to: 'TRANSLATED'},
        })}
      />,
    )

    const tooltip = openTooltip()

    expect(tooltip).toHaveTextContent('Updated while you were offline')
    expect(tooltip).not.toHaveTextContent('Just now')
    expect(tooltip).toHaveTextContent('Status: New → Translated')
  })

  it('names a status it has no label for as it comes', () => {
    render(
      <RemoteUpdateIndicator
        update={update({status: {from: 'REJECTED', to: 'FIXED'}})}
      />,
    )

    expect(openTooltip()).toHaveTextContent('Status: Rejected → Fixed')
  })

  it('lists the notes and counts the earlier changes', () => {
    const {unmount} = render(
      <RemoteUpdateIndicator
        update={update({notes: ['Issue added: Style, Minor']}, 1)}
      />,
    )
    let tooltip = openTooltip()
    expect(tooltip).toHaveTextContent('Just now')
    expect(tooltip).toHaveTextContent('Issue added: Style, Minor')
    expect(tooltip).toHaveTextContent('1 more change since you last opened it')
    unmount()

    render(<RemoteUpdateIndicator update={update({}, 3)} />)
    tooltip = openTooltip()
    expect(tooltip).toHaveTextContent('3 more changes since you last opened it')
  })
})

describe('relativeTime', () => {
  it('rounds the time elapsed down to the largest unit', () => {
    expect(relativeTime(NOW - 59 * 1000, NOW)).toBe('Just now')
    expect(relativeTime(NOW - 60 * 1000, NOW)).toBe('1 minute ago')
    expect(relativeTime(NOW - 60 * 60 * 1000, NOW)).toBe('1 hour ago')
    expect(relativeTime(NOW - 5 * 60 * 60 * 1000, NOW)).toBe('5 hours ago')
    expect(relativeTime(NOW - 2 * 24 * 60 * 60 * 1000, NOW)).toBe('2 days ago')
    // A clock that went back
    expect(relativeTime(NOW + 1000, NOW)).toBe('Just now')
  })
})
