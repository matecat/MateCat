import React from 'react'
import PropTypes from 'prop-types'
import {act, render, screen} from '@testing-library/react'
import {
  clearRemoteUpdate,
  getRemoteUpdate,
  markRemoteUpdate,
  resetRemoteUpdates,
  subscribeRemoteUpdates,
  useRemoteUpdate,
} from './remoteUpdates'

const Probe = ({sid}) => {
  const update = useRemoteUpdate(sid)
  return (
    <p>
      {update
        ? `${update.change.by} ${update.change.notes.join(',')} earlier ${update.earlier}`
        : 'no mark'}
    </p>
  )
}

Probe.propTypes = {
  sid: PropTypes.string.isRequired,
}

beforeEach(() => resetRemoteUpdates())

describe('remoteUpdates', () => {
  it('keeps the last change of a segment and counts the earlier ones', () => {
    jest.spyOn(Date, 'now').mockReturnValue(1000)
    markRemoteUpdate('101', {by: 'self', translationChanged: true})
    markRemoteUpdate(101, {by: 'user', name: 'Ann', notes: ['Issue deleted']})
    markRemoteUpdate('101', {by: 'offline'})

    expect(getRemoteUpdate('101')).toEqual({
      change: {by: 'offline', notes: [], translationChanged: false, at: 1000},
      earlier: 2,
    })
    expect(getRemoteUpdate('102')).toBeUndefined()
    jest.restoreAllMocks()
  })

  it('tells the listeners of every change, until they unsubscribe', () => {
    const listener = jest.fn()
    const unsubscribe = subscribeRemoteUpdates(listener)

    markRemoteUpdate('101', {by: 'other'})
    clearRemoteUpdate('101')
    // Nothing left to clear
    clearRemoteUpdate('101')
    unsubscribe()
    markRemoteUpdate('101', {by: 'other'})

    expect(listener).toHaveBeenCalledTimes(2)
  })

  it('re-renders the segment that reads its mark when it is set and cleared', () => {
    render(<Probe sid="101" />)
    expect(screen.getByText('no mark')).toBeInTheDocument()

    act(() => markRemoteUpdate('101', {by: 'user', name: 'Ann'}))
    act(() => markRemoteUpdate('101', {by: 'user', name: 'Ann', notes: ['x']}))
    expect(screen.getByText('user x earlier 1')).toBeInTheDocument()

    act(() => clearRemoteUpdate('101'))
    expect(screen.getByText('no mark')).toBeInTheDocument()
  })

  it('forgets every mark on reset', () => {
    render(<Probe sid="101" />)
    act(() => markRemoteUpdate('101', {by: 'other'}))

    act(() => resetRemoteUpdates())

    expect(screen.getByText('no mark')).toBeInTheDocument()
    expect(getRemoteUpdate('101')).toBeUndefined()
  })
})
