import {act, renderHook} from '@testing-library/react'
import {ISSUE_MESSAGE, useIssueMessage} from './useIssueMessage'
import SegmentStore from '../../../../stores/SegmentStore'
import SegmentConstants from '../../../../constants/SegmentConstants'

jest.mock('../../../../stores/SegmentStore', () => {
  const {EventEmitter} = require('events')
  return new EventEmitter()
})
jest.mock('../../../../constants/SegmentConstants', () => ({
  SHOW_ISSUE_MESSAGE: 'SHOW_ISSUE_MESSAGE',
}))

const emit = (sid, type) =>
  act(() => {
    SegmentStore.emit(SegmentConstants.SHOW_ISSUE_MESSAGE, sid, type)
  })

test('maps the message type sent for this segment', () => {
  const {result} = renderHook(() => useIssueMessage('100'))
  expect(result.current[0]).toBeNull()

  emit('100', 1)
  expect(result.current[0]).toBe(ISSUE_MESSAGE.MANDATORY)
  emit(100, 2)
  expect(result.current[0]).toBe(ISSUE_MESSAGE.SELECTION)
  emit('100', 0)
  expect(result.current[0]).toBeNull()
})

test('ignores messages for other segments', () => {
  const {result} = renderHook(() => useIssueMessage('100'))
  emit('200', 1)
  expect(result.current[0]).toBeNull()
})

test('can be cleared by the panel', () => {
  const {result} = renderHook(() => useIssueMessage('100'))
  emit('100', 1)
  act(() => result.current[1](null))
  expect(result.current[0]).toBeNull()
})

test('stops listening once unmounted', () => {
  const {unmount} = renderHook(() => useIssueMessage('100'))
  unmount()
  expect(SegmentStore.listenerCount(SegmentConstants.SHOW_ISSUE_MESSAGE)).toBe(
    0,
  )
})
