import {
  act,
  fireEvent,
  render,
  renderHook,
  screen,
} from '@testing-library/react'
import {useDeleteIssueWithUndo} from './useDeleteIssueWithUndo'
import CatToolActions from '../../../../actions/CatToolActions'
import SegmentActions from '../../../../actions/SegmentActions'

jest.mock('../../../../actions/CatToolActions', () => ({
  addNotification: jest.fn(),
  removeAllNotifications: jest.fn(),
}))
jest.mock('../../../../actions/SegmentActions', () => ({
  deleteIssue: jest.fn(),
}))

const issue = {id: 9}

const setup = () => {
  const onHide = jest.fn()
  const onRestore = jest.fn()
  const view = renderHook(() =>
    useDeleteIssueWithUndo({sid: '100', onHide, onRestore}),
  )
  act(() => view.result.current(issue))
  const notification = CatToolActions.addNotification.mock.calls[0][0]
  return {...view, onHide, onRestore, notification}
}

test('hides the issue at once and deletes it when the notification closes', () => {
  const {onHide, notification} = setup()

  expect(onHide).toHaveBeenCalledWith(9)
  expect(SegmentActions.deleteIssue).not.toHaveBeenCalled()

  notification.closeCallback()
  expect(SegmentActions.deleteIssue).toHaveBeenCalledWith(issue, '100')

  notification.closeCallback()
  expect(SegmentActions.deleteIssue).toHaveBeenCalledTimes(1)
})

test('Undo restores the issue and cancels the deletion', () => {
  const {onRestore, notification} = setup()
  render(notification.text)

  fireEvent.click(screen.getByText('Undo'))

  expect(onRestore).toHaveBeenCalledWith(9)
  expect(CatToolActions.addNotification).toHaveBeenLastCalledWith(
    expect.objectContaining({text: 'The issue has been restored.'}),
  )
  notification.closeCallback()
  expect(SegmentActions.deleteIssue).not.toHaveBeenCalled()
})

test('leaving the page deletes the pending issues', () => {
  const {notification} = setup()

  window.dispatchEvent(new Event('pagehide'))
  expect(SegmentActions.deleteIssue).toHaveBeenCalledWith(issue, '100')

  notification.closeCallback()
  expect(SegmentActions.deleteIssue).toHaveBeenCalledTimes(1)
})

test('still deletes a pending issue on page unload after the panel closes', () => {
  const {unmount, notification} = setup()
  unmount()

  window.dispatchEvent(new Event('pagehide'))
  expect(SegmentActions.deleteIssue).toHaveBeenCalledWith(issue, '100')

  notification.closeCallback()
  expect(SegmentActions.deleteIssue).toHaveBeenCalledTimes(1)
})

test('closes the Undo notification once the deletion is sent on page exit', () => {
  setup()
  CatToolActions.removeAllNotifications.mockClear()

  window.dispatchEvent(new Event('pagehide'))

  expect(SegmentActions.deleteIssue).toHaveBeenCalledWith(issue, '100')
  expect(CatToolActions.removeAllNotifications).toHaveBeenCalled()
})

test('does not delete when the reviewer is only asked whether to leave', () => {
  const {notification} = setup()
  window.dispatchEvent(new Event('beforeunload'))
  expect(SegmentActions.deleteIssue).not.toHaveBeenCalled()
  // Let the deletion go, so its page-exit listener does not outlive the test
  notification.closeCallback()
})

test('stops listening for page unload once nothing is pending', () => {
  const removeListener = jest.spyOn(window, 'removeEventListener')
  const {notification} = setup()

  notification.closeCallback()
  expect(removeListener).toHaveBeenCalledWith('pagehide', expect.any(Function))

  window.dispatchEvent(new Event('pagehide'))
  expect(SegmentActions.deleteIssue).toHaveBeenCalledTimes(1)
  removeListener.mockRestore()
})
