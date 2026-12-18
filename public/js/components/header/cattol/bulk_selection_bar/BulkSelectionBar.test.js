import React from 'react'
import {render, screen, fireEvent, act} from '@testing-library/react'

import BulkSelectionBar from './BulkSelectionBar'
import SegmentStore from '../../../../stores/SegmentStore'
import SegmentConstants from '../../../../constants/SegmentConstants'
import SegmentActions from '../../../../actions/SegmentActions'
import CatToolActions from '../../../../actions/CatToolActions'
import ModalsActions from '../../../../actions/ModalsActions'
import {removeNotification} from '../../../../actions/notificationActions'

jest.mock('../../../../actions/SegmentActions', () => ({
  __esModule: true,
  default: {
    approveFilteredSegments: jest.fn(),
    translateFilteredSegments: jest.fn(),
    removeSegmentsOnBulk: jest.fn(),
    expectBulkStatusChange: jest.fn(),
  },
}))

jest.mock('../../../../actions/CatToolActions', () => ({
  __esModule: true,
  default: {
    addNotification: jest.fn(),
    onRender: jest.fn(),
    reloadQualityReport: jest.fn(),
  },
}))

jest.mock('../../../../actions/notificationActions', () => ({
  __esModule: true,
  removeNotification: jest.fn(),
}))

jest.mock('../../../../actions/ModalsActions', () => ({
  __esModule: true,
  default: {
    showModalComponent: jest.fn(),
  },
}))

const setSegments = (segments) =>
  act(() => {
    SegmentStore.emitChange(
      SegmentConstants.SET_BULK_SELECTION_SEGMENTS,
      segments,
    )
  })

const errorNotifications = () =>
  CatToolActions.addNotification.mock.calls
    .map(([notification]) => notification)
    .filter((notification) => notification.type === 'error')

// Clicking the bulk-action button only opens the confirm modal; the actual status
// change only runs once the modal's successCallback (the "Confirm" button) fires.
// These helpers read the latest showModalComponent call to simulate the user
// confirming or cancelling, the same way a real ConfirmMessageModal would.
const latestBulkModalProps = () => {
  const [, props] = ModalsActions.showModalComponent.mock.calls.at(-1)
  return props
}
const confirmBulkModal = () => act(() => latestBulkModalProps().successCallback())
const cancelBulkModal = () => act(() => latestBulkModalProps().cancelCallback())

beforeEach(() => {
  global.config = {}
  jest.clearAllMocks()
  // No socket by default: the page reads the segments again once the request is sent
  SegmentActions.expectBulkStatusChange.mockResolvedValue(false)
})

const noticeTitles = () =>
  CatToolActions.addNotification.mock.calls.map(([n]) => n.title)

test('renders nothing when not active, regardless of selection', () => {
  const {container} = render(<BulkSelectionBar isReview={false} />)
  setSegments([1, 2])
  expect(container).toBeEmptyDOMElement()
})

test('reports whether there is a selection via onActiveChange, independently of the active prop', () => {
  const onActiveChange = jest.fn()
  render(
    <BulkSelectionBar
      isReview={false}
      active={false}
      onActiveChange={onActiveChange}
    />,
  )
  expect(onActiveChange).toHaveBeenLastCalledWith(false)

  setSegments([1, 2])
  expect(onActiveChange).toHaveBeenLastCalledWith(true)

  act(() => {
    SegmentStore.emitChange(SegmentConstants.REMOVE_SEGMENTS_ON_BULK)
  })
  expect(onActiveChange).toHaveBeenLastCalledWith(false)
})

test('shows the singular label for a single selected segment', () => {
  render(<BulkSelectionBar isReview={false} active={true} />)
  setSegments([1])
  expect(screen.getByText('1 Segment selected')).toBeInTheDocument()
})

test('shows the plural label and translates the filtered segments when marking as translated', async () => {
  SegmentActions.translateFilteredSegments.mockResolvedValue()
  render(<BulkSelectionBar isReview={false} active={true} />)
  setSegments([1, 2])

  expect(screen.getByText('2 Segments selected')).toBeInTheDocument()

  fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
  await act(async () => confirmBulkModal())

  expect(SegmentActions.translateFilteredSegments).toHaveBeenCalledWith(
    [1, 2],
    undefined,
  )
  expect(CatToolActions.onRender).toHaveBeenCalledWith({segmentToOpen: 1})
  expect(SegmentActions.removeSegmentsOnBulk).toHaveBeenCalledTimes(1)
})

test('approves the filtered segments and reloads the quality report when reviewing', async () => {
  SegmentActions.approveFilteredSegments.mockResolvedValue()
  render(<BulkSelectionBar isReview={true} active={true} />)
  setSegments([5, 6])

  fireEvent.click(screen.getByText('MARK AS APPROVED'))
  await act(async () => confirmBulkModal())

  expect(SegmentActions.approveFilteredSegments).toHaveBeenCalledWith(
    [5, 6],
    undefined,
  )
  expect(CatToolActions.onRender).toHaveBeenCalledWith({segmentToOpen: 5})
  expect(CatToolActions.reloadQualityReport).toHaveBeenCalledTimes(1)
  expect(SegmentActions.removeSegmentsOnBulk).toHaveBeenCalledTimes(1)
})

describe('with the socket up', () => {
  test('waits for the completion instead of reading the segments again, and says when it is done', async () => {
    let complete
    SegmentActions.expectBulkStatusChange.mockReturnValue(
      new Promise((resolve) => {
        complete = resolve
      }),
    )
    SegmentActions.approveFilteredSegments.mockResolvedValue()
    render(<BulkSelectionBar isReview={true} active={true} />)
    setSegments([5, 6])

    fireEvent.click(screen.getByText('MARK AS APPROVED'))
    await act(async () => confirmBulkModal())

    // The worker has not written the change yet: reading now would show the old statuses
    expect(SegmentActions.expectBulkStatusChange).toHaveBeenCalledWith([5, 6])
    expect(noticeTitles()).toEqual(['Changing segment status'])
    expect(CatToolActions.onRender).not.toHaveBeenCalled()

    await act(async () => complete(true))

    expect(noticeTitles()).toEqual([
      'Changing segment status',
      'Segment status changed',
    ])
    expect(CatToolActions.onRender).not.toHaveBeenCalled()
    expect(CatToolActions.reloadQualityReport).toHaveBeenCalledTimes(1)
  })

  test('starts waiting before the request is sent, since a small bulk can complete first', async () => {
    const order = []
    SegmentActions.expectBulkStatusChange.mockImplementation(() => {
      order.push('wait')
      return Promise.resolve(true)
    })
    SegmentActions.translateFilteredSegments.mockImplementation(() => {
      order.push('send')
      return Promise.resolve()
    })
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    expect(order).toEqual(['wait', 'send'])
  })

  test('counts only the segments the server changed', async () => {
    SegmentActions.expectBulkStatusChange.mockResolvedValue(true)
    SegmentActions.translateFilteredSegments.mockResolvedValue([2])
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1, 2])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    const done = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .find((n) => n.title === 'Segment status changed')
    expect(done.text).toBe('The status of 1 segment has been changed.')
  })

  test('replaces the progress notice with a success notice of its own, which dismisses itself', async () => {
    SegmentActions.expectBulkStatusChange.mockResolvedValue(true)
    SegmentActions.translateFilteredSegments.mockResolvedValue([])
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1, 2])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    const notices = CatToolActions.addNotification.mock.calls.map(([n]) => n)
    const progress = notices.find((n) => n.title === 'Changing segment status')
    const done = notices.find((n) => n.title === 'Segment status changed')
    expect(done.uid).not.toBe(progress.uid)
    expect(done.autoDismiss).not.toBe(false)
    expect(removeNotification).toHaveBeenCalledWith({uid: progress.uid})
  })

  test('hands the waiter of its own bulk to the request', async () => {
    const waiter = {}
    SegmentActions.expectBulkStatusChange.mockReturnValue(
      Object.assign(Promise.resolve(true), {waiter}),
    )
    SegmentActions.translateFilteredSegments.mockResolvedValue([])
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1, 2])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    expect(SegmentActions.translateFilteredSegments).toHaveBeenCalledWith(
      [1, 2],
      waiter,
    )
  })

  test('gives each bulk its own notice, so one finishing cannot replace the other', async () => {
    SegmentActions.translateFilteredSegments.mockResolvedValue()
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1])
    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())
    setSegments([2])
    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    const uids = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .filter((n) => n.title === 'Changing segment status')
      .map((n) => n.uid)
    expect(uids).toHaveLength(2)
    expect(uids[0]).not.toBe(uids[1])
  })

  test('reads the segments again when the completion does not come', async () => {
    SegmentActions.translateFilteredSegments.mockResolvedValue()
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1, 2])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    expect(CatToolActions.onRender).toHaveBeenCalledWith({segmentToOpen: 1})
    expect(noticeTitles()).not.toContain('Segment status changed')
  })
})

test('shows a loading state while the status change is in flight', async () => {
  let resolveApprove
  SegmentActions.approveFilteredSegments.mockReturnValue(
    new Promise((resolve) => {
      resolveApprove = resolve
    }),
  )
  render(<BulkSelectionBar isReview={true} active={true} />)
  setSegments([1])

  fireEvent.click(screen.getByText('MARK AS APPROVED'))
  confirmBulkModal()

  expect(screen.getByText('Applying changes')).toBeInTheDocument()
  await act(async () => resolveApprove())
})

test('clears the selection when the back button is clicked', () => {
  render(<BulkSelectionBar isReview={false} active={true} />)
  setSegments([1, 2, 3])

  fireEvent.click(screen.getByText('back'))

  expect(SegmentActions.removeSegmentsOnBulk).toHaveBeenCalledTimes(1)
})

test('resets the selection when the store reports it was removed', () => {
  const {rerender} = render(
    <BulkSelectionBar isReview={false} active={true} />,
  )
  setSegments([1, 2, 3])
  expect(screen.getByText('3 Segments selected')).toBeInTheDocument()

  act(() => {
    SegmentStore.emitChange(SegmentConstants.REMOVE_SEGMENTS_ON_BULK)
  })

  // The count resets immediately, but with `active` held true the bar stays
  // mounted and shows it — same deferred-unmount contract as Search/
  // SegmentsFilter/QaComponent, where the parent (not the count) decides
  // when content actually unmounts, once its own close animation ends.
  expect(screen.getByText('0 Segments selected')).toBeInTheDocument()

  rerender(<BulkSelectionBar isReview={false} active={false} />)
  expect(screen.queryByText(/Segments selected/)).not.toBeInTheDocument()
})

test('toggles a single segment in and out of the bulk selection', () => {
  render(<BulkSelectionBar isReview={false} active={true} />)
  setSegments([1, 2])

  act(() => {
    SegmentStore.emitChange(SegmentConstants.TOGGLE_SEGMENT_ON_BULK, 1)
  })
  expect(screen.getByText('1 Segment selected')).toBeInTheDocument()

  act(() => {
    SegmentStore.emitChange(SegmentConstants.TOGGLE_SEGMENT_ON_BULK, 1)
  })
  expect(screen.getByText('2 Segments selected')).toBeInTheDocument()
})

describe('confirm modal before a bulk status change', () => {
  test('opens a confirm modal instead of changing status right away', () => {
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1, 2])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))

    expect(SegmentActions.translateFilteredSegments).not.toHaveBeenCalled()
    expect(ModalsActions.showModalComponent).toHaveBeenCalledTimes(1)
    const [, props, title] = ModalsActions.showModalComponent.mock.calls[0]
    expect(title).toBe('Bulk confirm segments')
    expect(typeof props.successCallback).toBe('function')
    expect(typeof props.cancelCallback).toBe('function')
  })

  test('cancelling the modal leaves the selection and status untouched', () => {
    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([1, 2])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    cancelBulkModal()

    expect(SegmentActions.translateFilteredSegments).not.toHaveBeenCalled()
    expect(screen.getByText('2 Segments selected')).toBeInTheDocument()
  })
})

// Refused bulk actions: SegmentActions rejects (403 from a stale/wrong-phase password, or a
// network error), and BulkSelectionBar must raise an error notification naming the job/revision
// and the segments that kept their previous status, rather than silently losing the selection.
describe('BulkSelectionBar refused bulk actions', () => {
  const SELECTED_SEGMENTS = [1201, 1202, 1203]

  beforeEach(() => {
    config.id_job = 4321
    config.revisionNumber = 1
  })

  test('a bulk approve that goes through raises no error notification', async () => {
    SegmentActions.approveFilteredSegments.mockResolvedValue(undefined)

    render(<BulkSelectionBar isReview={true} active={true} />)
    setSegments(SELECTED_SEGMENTS)

    fireEvent.click(screen.getByText('MARK AS APPROVED'))
    await act(async () => confirmBulkModal())

    expect(SegmentActions.approveFilteredSegments).toHaveBeenCalledWith(
      SELECTED_SEGMENTS,
      undefined,
    )
    expect(errorNotifications()).toHaveLength(0)
  })

  test('a refused bulk approve names the segments that kept their status', async () => {
    SegmentActions.approveFilteredSegments.mockRejectedValue({
      response: {status: 403},
      errors: [{message: 'the review password does not open this phase'}],
    })

    render(<BulkSelectionBar isReview={true} active={true} />)
    setSegments(SELECTED_SEGMENTS)

    fireEvent.click(screen.getByText('MARK AS APPROVED'))
    await act(async () => confirmBulkModal())

    const notifications = errorNotifications()
    expect(notifications).toHaveLength(1)

    const [notification] = notifications
    expect(notification.title).toBe(
      'The status of the selected segments was not changed',
    )
    expect(notification.autoDismiss).toBe(false)
    expect(notification.position).toBe('bl')
    expect(notification.allowHtml).toBeUndefined()

    render(<div>{notification.text}</div>)
    expect(
      screen.getByText(
        /3 segments kept their status: the change to APPROVED was refused because the review password does not open this phase\./,
      ),
    ).toBeInTheDocument()
    expect(
      screen.getByText(/Job 4321, revision 1 — segments 1201, 1202, 1203/),
    ).toBeInTheDocument()
  })

  test('the selection and the button come back after a refused bulk approve', async () => {
    SegmentActions.approveFilteredSegments.mockRejectedValue(
      new Error('network down'),
    )

    render(<BulkSelectionBar isReview={true} active={true} />)
    setSegments(SELECTED_SEGMENTS)

    fireEvent.click(screen.getByText('MARK AS APPROVED'))
    await act(async () => confirmBulkModal())

    expect(screen.queryByText('Applying changes')).not.toBeInTheDocument()
    expect(screen.getByText('MARK AS APPROVED')).toBeInTheDocument()
    expect(screen.getByText('3 Segments selected')).toBeInTheDocument()
    expect(SegmentActions.removeSegmentsOnBulk).not.toHaveBeenCalled()

    const [notification] = errorNotifications()
    render(<div>{notification.text}</div>)
    expect(
      screen.getByText(/refused because network down\./),
    ).toBeInTheDocument()
  })

  test('a refused bulk translate reports the translate phase and its own segments', async () => {
    SegmentActions.translateFilteredSegments.mockRejectedValue({
      errors: {message: 'the segments are locked'},
    })
    config.revisionNumber = null

    render(<BulkSelectionBar isReview={false} active={true} />)
    setSegments([77])

    fireEvent.click(screen.getByText('MARK AS TRANSLATED'))
    await act(async () => confirmBulkModal())

    const notifications = errorNotifications()
    expect(notifications).toHaveLength(1)
    expect(notifications[0].autoDismiss).toBe(false)

    render(<div>{notifications[0].text}</div>)
    expect(
      screen.getByText(
        /1 segments kept their status: the change to TRANSLATED was refused because the segments are locked\./,
      ),
    ).toBeInTheDocument()
    expect(screen.getByText(/Job 4321 — segments 77/)).toBeInTheDocument()
  })
})
