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
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../../common/Button/Button'
import IconClose from '../../../../img/icons/IconClose'
import {ReviewIssuesContext} from './ReviewIssuesContext'
import {useIssueCategories} from './hooks/useIssueCategories'
import {ISSUE_MESSAGE, useIssueMessage} from './hooks/useIssueMessage'
import {useDeleteIssueWithUndo} from './hooks/useDeleteIssueWithUndo'
import {collectIssues, getLatestVersionNumber} from './issueUtils'
import {IssueBanner} from './IssueBanner'
import {IssueList} from './IssueList/IssueList'
import {IssueForm} from './IssueForm/IssueForm'
import styles from './ReviewIssuesPanel.module.scss'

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

  // Plain divs on purpose: the cattool styles the header and section tags
  // globally (the nav bar and the segments), and those rules would leak in.
  return (
    <ReviewIssuesContext.Provider value={contextValue}>
      <div
        role="complementary"
        className={[
          styles.panel,
          message === ISSUE_MESSAGE.MANDATORY && styles.panelError,
          message === ISSUE_MESSAGE.SELECTION && styles.panelWarning,
        ]
          .filter(Boolean)
          .join(' ')}
      >
        <div className={styles.header}>
          <h4 className={styles.title}>
            Issues
            {issues.length > 0 && (
              <span className={styles.count}>{issues.length}</span>
            )}
          </h4>
          <Button
            type={BUTTON_TYPE.ICON}
            mode={BUTTON_MODE.GHOST}
            size={BUTTON_SIZE.ICON_XSMALL}
            onClick={() => SegmentActions.closeSegmentIssuePanel(segment.sid)}
            title="Close"
          >
            <IconClose />
          </Button>
        </div>

        <IssueBanner message={message} />

        {issues.length > 0 && <IssueList issues={issues} />}

        {isReview && canAct && (
          <div
            role="region"
            className={styles.newIssue}
            aria-labelledby={`new-issue-title-${segment.sid}`}
          >
            <h5
              id={`new-issue-title-${segment.sid}`}
              className={styles.sectionTitle}
            >
              New issue
            </h5>
            <IssueForm
              keyboardEnabled={editingIssueId === undefined}
              onSuccess={onIssueFiled}
            />
          </div>
        )}
      </div>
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
