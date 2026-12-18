import React, {useCallback, useEffect, useRef, useState} from 'react'
import classnames from 'classnames'
import SegmentActions from '../../../../actions/SegmentActions'
import SegmentConstants from '../../../../constants/SegmentConstants'
import SegmentStore from '../../../../stores/SegmentStore'
import CatToolActions from '../../../../actions/CatToolActions'
import {removeNotification} from '../../../../actions/notificationActions'
import ModalsActions from '../../../../actions/ModalsActions'
import ConfirmMessageModal from '../../../modals/ConfirmMessageModal'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../../../common/Button/Button'
import IconChevronLeft from '../../../../../img/icons/IconChevronLeft'
import CircleCheckmark from '../../../../../img/icons/CircleCheckmark'

// The bulk endpoints reject with {response, errors}; a plain Error can also reach us if the request
// never left the browser.
const describeBulkFailure = (error) => {
  const message = error?.errors?.[0]?.message ?? error?.errors?.message
  if (message) return message
  if (error?.response?.status) return `server answered ${error.response.status}`
  return error?.message ?? 'the request failed'
}

const MAX_LISTED_SEGMENTS = 20

const listSegments = (segments) =>
  segments.length > MAX_LISTED_SEGMENTS
    ? `${segments.slice(0, MAX_LISTED_SEGMENTS).join(', ')} and ${
        segments.length - MAX_LISTED_SEGMENTS
      } more`
    : segments.join(', ')

let bulkNoticeCount = 0
const countSegments = (count) =>
  count === 1 ? '1 segment' : `${count} segments`

const BulkSelectionBar = ({isReview, active, onActiveChange = () => {}}) => {
  const [selection, setSelection] = useState({count: 0, segmentsArray: []})
  const [changingStatus, setChangingStatus] = useState(false)

  // Report whether there's a selection to show, independently of `active`:
  // the parent needs this signal to decide when to open/keep-open the
  // shared header wrapper in the first place, so it can't come from
  // `active` itself (that's the parent telling us, not us telling it).
  useEffect(() => {
    onActiveChange(selection.count > 0)
  }, [selection.count, onActiveChange])

  const segmentsArrayRef = useRef(selection.segmentsArray)
  segmentsArrayRef.current = selection.segmentsArray

  const setSegmentsinBulk = useCallback((segments) => {
    setSelection({count: segments.length, segmentsArray: segments})
  }, [])

  const removeAll = useCallback(() => {
    setSelection({count: 0, segmentsArray: []})
  }, [])

  const toggleSegment = useCallback((sid) => {
    setSelection((prev) => {
      const index = prev.segmentsArray.indexOf(sid)
      const array =
        index > -1
          ? prev.segmentsArray.filter((_, i) => i !== index)
          : [...prev.segmentsArray, sid]
      return {count: array.length, segmentsArray: array}
    })
  }, [])

  const onClickBack = () => {
    SegmentActions.removeSegmentsOnBulk()
    setChangingStatus(false)
  }

  const onBulkFailed = (error) => {
    // Without this the bar keeps the spinner of a change that is not happening, and the selection is
    // silently left as it was. The selection is kept so the user can retry it, and the toast names
    // the segments that stayed behind and stays up until it is closed.
    setChangingStatus(false)
    const segments = segmentsArrayRef.current
    CatToolActions.addNotification({
      title: 'The status of the selected segments was not changed',
      text: (
        <>
          <p>
            {segments.length} segments kept their status: the change to{' '}
            {isReview ? 'APPROVED' : 'TRANSLATED'} was refused because{' '}
            {describeBulkFailure(error)}.
          </p>
          <p>
            Job {config.id_job}
            {config.revisionNumber
              ? `, revision ${config.revisionNumber}`
              : ''}{' '}
            — segments {listSegments(segments)}
          </p>
        </>
      ),
      type: 'error',
      position: 'bl',
      autoDismiss: false,
    })
  }

  /**
   * The request only queues the change: a worker writes it afterwards. Reading the segments again
   * right away would show the old statuses, so the page waits for the completion the socket sends,
   * and live updates show the new statuses in place. Without a socket, or if the completion is late,
   * it reads them again as it used to.
   */
  const performBulkStatusChange = () => {
    const segments = selection.segmentsArray
    const firstSegment = segmentsArrayRef.current[0]
    // Its own notice: a second bulk sent while this one is still completing must not replace it
    const noticeUid = `bulk-status-change-${++bulkNoticeCount}`
    setChangingStatus(true)
    const completed = SegmentActions.expectBulkStatusChange(segments)
    CatToolActions.addNotification({
      uid: noticeUid,
      title: 'Changing segment status',
      text: `Changing the status of ${countSegments(segments.length)}. Please don't edit them until this is done: we'll tell you when it's finished.`,
      type: 'info',
      autoDismiss: false,
    })
    let changed = segments.length
    const request = isReview
      ? SegmentActions.approveFilteredSegments(segments, completed.waiter)
      : SegmentActions.translateFilteredSegments(segments, completed.waiter)
    request
      .then((unchangeable = []) => {
        // The segments the server refused keep their status, and have their own warning
        changed = segments.length - (unchangeable?.length ?? 0)
        onClickBack()
        return completed
      })
      .then((viaSocket) => {
        if (viaSocket && changed > 0) {
          // A fresh uid: the progress notice keeps its instance, and its timer never started
          removeNotification({uid: noticeUid})
          CatToolActions.addNotification({
            uid: `${noticeUid}-done`,
            title: 'Segment status changed',
            text: `The status of ${countSegments(changed)} has been changed.`,
            type: 'success',
          })
        } else {
          removeNotification({uid: noticeUid})
          if (!viaSocket) CatToolActions.onRender({segmentToOpen: firstSegment})
        }
        if (isReview) CatToolActions.reloadQualityReport()
      })
      .catch((error) => {
        removeNotification({uid: noticeUid})
        onBulkFailed(error)
      })
  }

  const onClickBulk = () => {
    ModalsActions.showModalComponent(
      ConfirmMessageModal,
      {
        text: (
          <>
            <p>You are about to confirm the selected segments in bulk.</p>
            <p>
              Segments confirmed this way won&apos;t be saved to the translation
              memory.
            </p>
            <p>To save them to the TM, you need to confirm them one by one.</p>
          </>
        ),
        successCallback: performBulkStatusChange,
        cancelCallback: () => {},
        successText: 'Bulk confirm',
      },
      'Bulk confirm segments',
    )
  }

  useEffect(() => {
    SegmentStore.addListener(
      SegmentConstants.TOGGLE_SEGMENT_ON_BULK,
      toggleSegment,
    )
    SegmentStore.addListener(
      SegmentConstants.REMOVE_SEGMENTS_ON_BULK,
      removeAll,
    )
    SegmentStore.addListener(
      SegmentConstants.SET_BULK_SELECTION_SEGMENTS,
      setSegmentsinBulk,
    )

    return () => {
      SegmentStore.removeListener(
        SegmentConstants.TOGGLE_SEGMENT_ON_BULK,
        toggleSegment,
      )
      SegmentStore.removeListener(
        SegmentConstants.REMOVE_SEGMENTS_ON_BULK,
        removeAll,
      )
      SegmentStore.removeListener(
        SegmentConstants.SET_BULK_SELECTION_SEGMENTS,
        setSegmentsinBulk,
      )
    }
    // Subscribe once on mount: the handlers are re-created every render and
    // re-subscribing on each render would change the listener order
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  let buttonClass = classnames({
    'approve-all-segments': true,
    'translated-all-bulked': !isReview,
    'approved-all-bulked': isReview,
    'approved-2nd-pass':
      config.secondRevisionsCount &&
      config.revisionNumber &&
      config.revisionNumber === 2,
  })
  // Driven by `active` (not `selection.count` directly) so the parent can
  // keep this mounted through its own close animation, same as
  // Search/SegmentsFilter/QaComponent — the count may already be 0 while
  // that collapse is still playing out.
  return active ? (
    <div className="bulk-approve-bar">
      <div className="bulk-back-info">
        <div className="bulk-back">
          <Button
            mode={BUTTON_MODE.GHOST}
            size={BUTTON_SIZE.SMALL}
            onClick={onClickBack}
          >
            <IconChevronLeft size={16} /> back
          </Button>
        </div>
        {selection.count === 1 ? (
          <div className="bulk-info">
            <b>{selection.count} Segment selected</b>
          </div>
        ) : (
          <div className="bulk-info">
            <b>{selection.count} Segments selected</b>
          </div>
        )}
      </div>

      {changingStatus ? (
        <div className="bulk-activity-icons">
          <div className="label-filters labl">
            Applying changes
            <div className="loader" />
          </div>
        </div>
      ) : (
        <div className="bulk-activity-icons">
          <Button
            className={`mark-button ${buttonClass}`}
            type={BUTTON_TYPE.PRIMARY}
            mode={BUTTON_MODE.OUTLINE}
            onClick={onClickBulk}
          >
            <div>
              <CircleCheckmark />
            </div>
            {isReview ? 'MARK AS APPROVED' : 'MARK AS TRANSLATED'}
          </Button>
        </div>
      )}
    </div>
  ) : null
}

export default BulkSelectionBar
