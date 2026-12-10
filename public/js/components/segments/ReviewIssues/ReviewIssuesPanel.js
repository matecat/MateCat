import React, {
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
} from 'react'
import PropTypes from 'prop-types'
import SegmentActions from '../../../actions/SegmentActions'
import CatToolActions from '../../../actions/CatToolActions'
import SegmentUtils from '../../../utils/segmentUtils'
import {SegmentContext} from '../SegmentContext'
import {
  SegmentSidePanel,
  SIDE_PANEL_ACCENT,
  SidePanelSection,
} from '../SegmentSidePanel'
import {ReviewIssuesContext} from './ReviewIssuesContext'
import {useIssueCategories} from './hooks/useIssueCategories'
import {ISSUE_MESSAGE, useIssueMessage} from './hooks/useIssueMessage'
import {useDeleteIssueWithUndo} from './hooks/useDeleteIssueWithUndo'
import {collectIssues, getLatestVersionNumber} from './issueUtils'
import {IssueBanner} from './IssueBanner'
import {IssueList} from './IssueList/IssueList'
import {IssueForm} from './IssueForm/IssueForm'

/**
 * Side panel of a segment in revise: the issues already filed on it and the
 * form to file a new one.
 */
export const ReviewIssuesPanel = ({segment, isReview, selection = null}) => {
  const {removeSelection} = useContext(SegmentContext)
  const categories = useIssueCategories()
  const [message, setMessage] = useIssueMessage(segment.sid)

  const [editingIssueId, setEditingIssueId] = useState()
  const [lastAddedIssueId, setLastAddedIssueId] = useState()
  const [hiddenIssueIds, setHiddenIssueIds] = useState([])

  const issues = useMemo(
    () =>
      collectIssues(segment.versions).filter(
        ({id}) => !hiddenIssueIds.includes(id),
      ),
    [segment.versions, hiddenIssueIds],
  )
  const version = getLatestVersionNumber(segment.versions)
  const canAct =
    !SegmentUtils.isLockedSegment(segment) || Boolean(segment.unlocked)

  const deleteIssue = useDeleteIssueWithUndo({
    sid: segment.sid,
    onHide: (issueId) => {
      setHiddenIssueIds((ids) => [...ids, issueId])
      setEditingIssueId((id) => (id === issueId ? undefined : id))
    },
    onRestore: (issueId) =>
      setHiddenIssueIds((ids) => ids.filter((id) => id !== issueId)),
  })

  const onIssueFiled = useCallback(
    (issueId) => {
      setMessage(null)
      removeSelection?.()
      SegmentActions.unlockEditArea(segment.sid)
      setLastAddedIssueId(issueId)
    },
    [removeSelection, segment.sid, setMessage],
  )

  // Closing the panel closes a pending "Issue deleted" notification too, and
  // closing it is what deletes the issue on the server.
  useEffect(
    () => () => setTimeout(() => CatToolActions.removeAllNotifications()),
    [],
  )

  const contextValue = {
    segment,
    version,
    selection,
    isReview,
    canAct,
    categories,
    editingIssueId,
    setEditingIssueId,
    lastAddedIssueId,
    deleteIssue,
  }

  const accent =
    message === ISSUE_MESSAGE.MANDATORY
      ? SIDE_PANEL_ACCENT.ERROR
      : message === ISSUE_MESSAGE.SELECTION
        ? SIDE_PANEL_ACCENT.WARNING
        : SIDE_PANEL_ACCENT.DEFAULT

  return (
    <ReviewIssuesContext.Provider value={contextValue}>
      <SegmentSidePanel
        title="Issues"
        count={issues.length}
        accent={accent}
        onClose={() => SegmentActions.closeSegmentIssuePanel(segment.sid)}
      >
        <IssueBanner message={message} />

        {issues.length > 0 && <IssueList issues={issues} />}

        {isReview && canAct && (
          <SidePanelSection
            id={`new-issue-title-${segment.sid}`}
            title="Add new issue"
            label
          >
            <IssueForm
              keyboardEnabled={editingIssueId === undefined}
              onSuccess={onIssueFiled}
            />
          </SidePanelSection>
        )}
      </SegmentSidePanel>
    </ReviewIssuesContext.Provider>
  )
}

ReviewIssuesPanel.propTypes = {
  segment: PropTypes.shape({
    sid: PropTypes.oneOfType([PropTypes.string, PropTypes.number]).isRequired,
    versions: PropTypes.arrayOf(
      PropTypes.shape({
        version_number: PropTypes.number,
        issues: PropTypes.array,
      }),
    ).isRequired,
    unlocked: PropTypes.bool,
  }).isRequired,
  isReview: PropTypes.bool,
  selection: PropTypes.object,
}
