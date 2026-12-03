import React, {useEffect, useRef, useState} from 'react'
import PropTypes from 'prop-types'
import SegmentActions from '../../../../actions/SegmentActions'
import CommonUtils from '../../../../utils/commonUtils'
import {Input, INPUT_SIZE} from '../../../common/Input/Input'
import {formatPanelDate} from '../../SegmentSidePanel'
import styles from './IssueList.module.scss'

// source_page of a comment: the phase its author wrote it from
const AUTHOR_BY_SOURCE_PAGE = {
  1: {label: 'Translator', className: styles.authorTranslator},
  2: {label: 'Reviewer', className: styles.authorReviewer},
  3: {label: 'Reviewer', className: styles.authorReviewer2},
}

export const IssueComments = ({
  sid,
  issue,
  draft,
  onDraftChange,
  autoFocus = false,
}) => {
  const [isSending, setIsSending] = useState(false)
  const inputRef = useRef()

  useEffect(() => {
    if (autoFocus) inputRef.current?.focus()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const comments = (issue.comments ?? [])
    .filter((comment) => AUTHOR_BY_SOURCE_PAGE[comment.source_page])
    .reverse()

  const onSubmit = (event) => {
    event.preventDefault()
    const message = draft.trim()
    if (!message || isSending) return

    setIsSending(true)
    // No source_page: the server attributes the comment to the phase the
    // password resolves to.
    SegmentActions.submitIssueComment(sid, issue.id, {message})
      .then(() => onDraftChange(''))
      .catch(() => CommonUtils.genericErrorAlertMessage())
      .finally(() => setIsSending(false))
  }

  return (
    <div className={styles.comments}>
      {issue.target_text && (
        <div className={styles.selectedText}>
          <b>Selected text:</b> {issue.target_text}
        </div>
      )}
      {comments.length > 0 && (
        <ul className={styles.commentList}>
          {comments.map((comment) => {
            const author = AUTHOR_BY_SOURCE_PAGE[comment.source_page]
            return (
              <li key={comment.id} className={styles.comment}>
                <span className={author.className}>{author.label}</span>{' '}
                <span className={styles.commentDate}>
                  ({formatPanelDate(comment.create_date)}):
                </span>{' '}
                {comment.comment}
              </li>
            )
          })}
        </ul>
      )}
      <form onSubmit={onSubmit} data-testid="issue-comment-form">
        <Input
          ref={inputRef}
          name={`issue-comment-${issue.id}`}
          size={INPUT_SIZE.COMPRESSED}
          autoComplete="off"
          value={draft}
          readOnly={isSending}
          placeholder="Add a comment + press Enter"
          onChange={(event) => onDraftChange(event.target.value)}
        />
      </form>
    </div>
  )
}

IssueComments.propTypes = {
  autoFocus: PropTypes.bool,
  // The unsent comment, owned by the caller so it survives closing the comments
  draft: PropTypes.string.isRequired,
  onDraftChange: PropTypes.func.isRequired,
  sid: PropTypes.oneOfType([PropTypes.string, PropTypes.number]).isRequired,
  issue: PropTypes.shape({
    id: PropTypes.oneOfType([PropTypes.string, PropTypes.number]).isRequired,
    target_text: PropTypes.string,
    comments: PropTypes.arrayOf(
      PropTypes.shape({
        id: PropTypes.oneOfType([PropTypes.string, PropTypes.number]),
        source_page: PropTypes.oneOfType([PropTypes.string, PropTypes.number]),
        create_date: PropTypes.string,
        comment: PropTypes.string,
      }),
    ),
  }).isRequired,
}
