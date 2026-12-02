import React, {useCallback, useEffect, useRef} from 'react'
import CatToolActions from '../../../../actions/CatToolActions'
import SegmentActions from '../../../../actions/SegmentActions'

const UNDO_TIMEOUT = 10000
const RESTORED_TIMEOUT = 5000

/**
 * Deletes an issue after an undo window. The issue is hidden at once and
 * deleted on the server when the notification closes, or when the page is left
 * before that; Undo shows it again.
 *
 * @param {object} options
 * @param {string|number} options.sid
 * @param {(issueId: number) => void} options.onHide
 * @param {(issueId: number) => void} options.onRestore
 * @returns {(issue: object) => void}
 */
export const useDeleteIssueWithUndo = ({sid, onHide, onRestore}) => {
  // Deletions waiting for their notification to close, by issue id
  const pendingRef = useRef(new Map())

  const latestRef = useRef()
  latestRef.current = {sid, onHide, onRestore}

  useEffect(() => {
    const pending = pendingRef.current
    const flushPending = () => {
      pending.forEach((issue) =>
        SegmentActions.deleteIssue(issue, latestRef.current.sid),
      )
      pending.clear()
    }
    window.addEventListener('beforeunload', flushPending)
    return () => window.removeEventListener('beforeunload', flushPending)
  }, [])

  return useCallback((issue) => {
    const {onHide} = latestRef.current
    const pending = pendingRef.current

    onHide(issue.id)
    pending.set(issue.id, issue)
    CatToolActions.removeAllNotifications()

    const undo = (event) => {
      event.preventDefault()
      pending.delete(issue.id)
      latestRef.current.onRestore(issue.id)
      CatToolActions.removeAllNotifications()
      CatToolActions.addNotification({
        title: 'Issue deleted',
        text: 'The issue has been restored.',
        type: 'warning',
        position: 'bl',
        timer: RESTORED_TIMEOUT,
      })
    }

    CatToolActions.addNotification({
      title: 'Issue deleted',
      text: (
        <>
          The selected issue has been deleted.{' '}
          <a href="#" onClick={undo}>
            Undo
          </a>
        </>
      ),
      type: 'warning',
      position: 'bl',
      timer: UNDO_TIMEOUT,
      closeCallback: () => {
        if (!pending.has(issue.id)) return
        pending.delete(issue.id)
        SegmentActions.deleteIssue(issue, latestRef.current.sid)
      },
    })
  }, [])
}
