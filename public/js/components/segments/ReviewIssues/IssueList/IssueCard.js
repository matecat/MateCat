import React, {useContext, useEffect, useState} from 'react'
import PropTypes from 'prop-types'
import {ReviewIssuesContext} from '../ReviewIssuesContext'
import {ApplicationWrapperContext} from '../../../common/ApplicationWrapper/ApplicationWrapperContext'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../../../common/Button/Button'
import {Badge, BADGE_MODE, BADGE_TYPE} from '../../../common/Badge'
import IconEdit from '../../../../../img/icons/IconEdit'
import Trash from '../../../../../img/icons/Trash'
import CommentsSquareIcon from '../../../../../img/icons/CommentsSquareIcon'
import CommentsSquareIconFilled from '../../../../../img/icons/CommentsSquareIconFilled'
import {canUserManageIssue, getSeverityShortLabel} from '../issueUtils'
import {IssueComments} from './IssueComments'
import {IssueForm} from '../IssueForm/IssueForm'
import styles from './IssueList.module.scss'

export const IssueCard = ({issue}) => {
  const {
    segment,
    isReview,
    canAct,
    categories,
    editingIssueId,
    setEditingIssueId,
    lastAddedIssueId,
    deleteIssue,
  } = useContext(ReviewIssuesContext)
  const {userInfo} = useContext(ApplicationWrapperContext)

  const isEditing = editingIssueId === issue.id
  const [comments, setComments] = useState({open: false, autoFocus: false})
  // Held here, not in IssueComments: closing the comments unmounts them, and
  // an unsent comment, or one being sent, must still be there when they open
  // again.
  const [commentDraft, setCommentDraft] = useState('')
  const [isSendingComment, setIsSendingComment] = useState(false)

  // A new issue on selected text opens its comments, so the reviewer can say
  // what is wrong with that text.
  useEffect(() => {
    if (lastAddedIssueId === issue.id && issue.target_text) {
      setComments({open: true, autoFocus: false})
    }
  }, [lastAddedIssueId, issue.id, issue.target_text])

  const category = categories.getCategory(issue.id_category)
  const severity = categories.getSeverity(issue.id_category, issue.severity)
  const severityLabel = severity?.label ?? issue.severity ?? ''

  const canManage =
    isReview &&
    issue.revision_number <= config.revisionNumber &&
    canUserManageIssue(issue, userInfo)

  const toggleComments = () => {
    setComments(({open}) => ({open: !open, autoFocus: !open}))
    setEditingIssueId(undefined)
  }

  const toggleEdit = () => {
    setEditingIssueId(isEditing ? undefined : issue.id)
    setComments({open: false, autoFocus: false})
  }

  const hasComments = issue.comments?.length > 0 || Boolean(issue.target_text)

  return (
    <div
      className={[
        styles.card,
        (isEditing || comments.open) && styles.cardExpanded,
      ]
        .filter(Boolean)
        .join(' ')}
      data-testid={`issue-card-${issue.id}`}
    >
      <div className={styles.cardHeader}>
        <span
          className={styles.cardCategory}
          title={category?.label ?? issue.category}
        >
          {category?.label ?? issue.category}
        </span>
        <Badge
          type={BADGE_TYPE.GREY}
          mode={BADGE_MODE.OUTLINE}
          tooltip={severityLabel}
        >
          {severity ? getSeverityShortLabel(severity) : severityLabel}
        </Badge>
        {canAct && (
          <div className={styles.cardActions}>
            <Button
              type={BUTTON_TYPE.ICON}
              mode={BUTTON_MODE.BASIC}
              size={BUTTON_SIZE.ICON_SMALL}
              onClick={toggleComments}
              active={comments.open}
              className={comments.open ? styles.actionActive : undefined}
              title="Comments"
            >
              {hasComments ? (
                <CommentsSquareIconFilled size={18} />
              ) : (
                <CommentsSquareIcon size={18} />
              )}
            </Button>
            {canManage && (
              <>
                <Button
                  type={BUTTON_TYPE.ICON}
                  mode={BUTTON_MODE.BASIC}
                  size={BUTTON_SIZE.ICON_SMALL}
                  onClick={toggleEdit}
                  active={isEditing}
                  className={isEditing ? styles.actionActive : undefined}
                  title="Edit issue"
                >
                  <IconEdit size={18} />
                </Button>
                <Button
                  type={BUTTON_TYPE.ICON}
                  mode={BUTTON_MODE.BASIC}
                  size={BUTTON_SIZE.ICON_SMALL}
                  onClick={() => deleteIssue(issue)}
                  title="Delete issue"
                >
                  <Trash size={18} />
                </Button>
              </>
            )}
          </div>
        )}
      </div>

      {comments.open && (
        <IssueComments
          sid={segment.sid}
          issue={issue}
          autoFocus={comments.autoFocus}
          draft={commentDraft}
          onDraftChange={setCommentDraft}
          isSending={isSendingComment}
          onSendingChange={setIsSendingComment}
        />
      )}
      {isEditing && (
        <div className={styles.editForm}>
          <IssueForm
            editingIssue={issue}
            keyboardEnabled
            onSuccess={() => setEditingIssueId(undefined)}
          />
        </div>
      )}
    </div>
  )
}

IssueCard.propTypes = {
  issue: PropTypes.shape({
    id: PropTypes.oneOfType([PropTypes.string, PropTypes.number]).isRequired,
    id_category: PropTypes.oneOfType([PropTypes.string, PropTypes.number])
      .isRequired,
    severity: PropTypes.string,
    category: PropTypes.string,
    revision_number: PropTypes.number,
    target_text: PropTypes.string,
    comments: PropTypes.array,
  }).isRequired,
}
