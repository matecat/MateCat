import React, {useCallback, useRef} from 'react'
import CatToolActions from '../../../../actions/CatToolActions'
import SegmentActions from '../../../../actions/SegmentActions'

const UNDO_TIMEOUT = 10000
const RESTORED_TIMEOUT = 5000
// Not beforeunload: the cattool asks there whether to leave, and a reviewer who
// stays would lose an issue the Undo still offers. pagehide fires only once the
// page is actually left.
const PAGE_EXIT_EVENT = 'pagehide'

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

  // The page-exit handler lives as long as a deletion is pending, not as long
  // as the panel: the notification outlives a closed panel, and so must the
  // deletion behind it.
  const flushRef = useRef()
  if (!flushRef.current) {
    flushRef.current = () => {
      pendingRef.current.forEach(({issue, sid}) =>
        SegmentActions.deleteIssue(issue, sid),
      )
      pendingRef.current.clear()
      window.removeEventListener(PAGE_EXIT_EVENT, flushRef.current)
      // pagehide also fires when the page goes into the back/forward cache: a
      // page restored from it must not offer an Undo for a deletion already
      // sent.
      CatToolActions.removeAllNotifications()
    }
  }

  const track = (issue) => {
    const pending = pendingRef.current
    if (pending.size === 0) {
      window.addEventListener(PAGE_EXIT_EVENT, flushRef.current)
    }
    pending.set(issue.id, {issue, sid: latestRef.current.sid})
  }

  // Returns the pending deletion of the issue, if any, and stops tracking it
  const untrack = (issueId) => {
    const pending = pendingRef.current
    const entry = pending.get(issueId)
    pending.delete(issueId)
    if (pending.size === 0) {
      window.removeEventListener(PAGE_EXIT_EVENT, flushRef.current)
    }
    return entry
  }

  return useCallback((issue) => {
    latestRef.current.onHide(issue.id)
    track(issue)
    CatToolActions.removeAllNotifications()

    const undo = (event) => {
      event.preventDefault()
      untrack(issue.id)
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
        const entry = untrack(issue.id)
        if (entry) SegmentActions.deleteIssue(entry.issue, entry.sid)
      },
    })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])
}
