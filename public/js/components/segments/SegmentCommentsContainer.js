import React, {useContext, useEffect, useMemo, useRef, useState} from 'react'
import {isUndefined, debounce} from 'lodash'
import CommentsStore from '../../stores/CommentsStore'
import CommentsActions from '../../actions/CommentsActions'
import CommentsConstants from '../../constants/CommentsConstants'
import SegmentActions from '../../actions/SegmentActions'
import {SegmentContext} from './SegmentContext'
import {MentionsInput} from 'react-mentions'
import Mention from '../common/Mention'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../common/Button/Button'
import {Checkbox, CHECKBOX_SIZE, CHECKBOX_STATE} from '../common/Checkbox'
import Trash from '../../../img/icons/Trash'
import Check from '../../../img/icons/Check'
import commonUtils from '../../utils/commonUtils'
import {
  formatPanelDate,
  SegmentSidePanel,
  SidePanelSection,
} from './SegmentSidePanel'
import styles from './SegmentCommentsContainer.module.scss'
import {escapeHtml} from '../../utils/escapeHtml'

const MESSAGE_TYPE = {resolve: 2, comment: 1}

// source_page of a comment: the phase its author wrote it from
const ROLE_BY_SOURCE_PAGE = {
  1: '(translator)',
  2: '(revisor)',
  3: '(2nd pass revisor)',
}

/**
 * Comments split into threads: a thread runs while the comments share a
 * thread_id, and is resolved when its last message resolves it.
 */
const groupIntoThreads = (comments) =>
  comments
    .reduce((threads, comment) => {
      const current = threads[threads.length - 1]
      if (current && current.id === comment.thread_id) {
        current.comments.push(comment)
      } else {
        threads.push({
          id: comment.thread_id,
          key: `thread-${comment.thread_id ?? 'open'}-${comment.id}`,
          comments: [comment],
        })
      }
      return threads
    }, [])
    .map((thread) => ({
      ...thread,
      resolved:
        Number(thread.comments[thread.comments.length - 1].message_type) ===
        MESSAGE_TYPE.resolve,
    }))

const nl2br = (str) =>
  (str + '').replace(/([^>\r\n]?)(\r\n|\n\r|\r|\n)/g, '$1<br />$2')

const SegmentCommentsContainer = () => {
  const {segment, userInfo} = useContext(SegmentContext)
  const {sid, original_sid: originalSid, splitted, openComments} = segment

  const localStorageKey = 'anonymous-comments' + userInfo?.user.uid

  // CommentsStore hands out the very array it stores and mutates it in place
  // (adding and resolving both push into it), so every read is copied here.
  // Without the copy setComments would be handed the reference it already has,
  // React would skip the render, and a resolved thread would never repaint.
  const [comments, setComments] = useState(() => [
    ...CommentsStore.getCommentsBySegment(originalSid),
  ])
  const [teamUsers, setTeamUsers] = useState(() => CommentsStore.getTeamUsers())
  const [sendCommentError, setSendCommentError] = useState(false)
  const [resolveThreadError, setResolveThreadError] = useState(false)
  const [mentionsInputValue, setMentionsInputValue] = useState('')
  const [mentionsMarkup, setMentionsMarkup] = useState('')
  const [anonymousComments, setAnonymousComments] = useState(
    () => commonUtils.getFromStorage(localStorageKey) === 'true',
  )

  const commentInputRef = useRef(null)
  const wrapRef = useRef(null)

  // saveDraft is debounced, so its body runs long after the render that built
  // it; it has to read the draft through a ref rather than close over it.
  const latestRef = useRef({})
  latestRef.current = {originalSid, mentionsInputValue}

  const saveDraft = useMemo(
    () =>
      debounce(() => {
        CommentsActions.saveDraftComment(
          latestRef.current.originalSid,
          latestRef.current.mentionsInputValue,
        )
      }, 500),
    [],
  )

  useEffect(() => {
    const updateComments = (updatedSid) => {
      if (
        isUndefined(updatedSid) ||
        parseInt(updatedSid) === parseInt(originalSid)
      ) {
        setComments([...CommentsStore.getCommentsBySegment(originalSid)])
      }
    }
    const setFocusOnInput = () => commentInputRef.current.focus()

    updateComments(sid)
    CommentsStore.addListener(CommentsConstants.ADD_COMMENT, updateComments)
    CommentsStore.addListener(CommentsConstants.DELETE_COMMENT, updateComments)
    CommentsStore.addListener(CommentsConstants.STORE_COMMENTS, updateComments)
    CommentsStore.addListener(CommentsConstants.SET_FOCUS, setFocusOnInput)
    CommentsStore.addListener(CommentsConstants.SET_TEAM_USERS, setTeamUsers)

    return () => {
      CommentsStore.removeListener(
        CommentsConstants.ADD_COMMENT,
        updateComments,
      )
      CommentsStore.removeListener(
        CommentsConstants.DELETE_COMMENT,
        updateComments,
      )
      CommentsStore.removeListener(
        CommentsConstants.STORE_COMMENTS,
        updateComments,
      )
      CommentsStore.removeListener(CommentsConstants.SET_FOCUS, setFocusOnInput)
      CommentsStore.removeListener(
        CommentsConstants.SET_TEAM_USERS,
        setTeamUsers,
      )
    }
  }, [sid, originalSid])

  useEffect(() => {
    const draftText = CommentsStore.getDraftComment(sid)
    if (draftText) setMentionsInputValue(draftText)
    commentInputRef.current.focus()
    // Mount only, matching the class's componentDidMount.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // componentDidUpdate in the class: after every render, including the first.
  useEffect(() => {
    const wrap = wrapRef.current
    if (!wrap) return
    const maxScrollTop = wrap.scrollHeight - wrap.clientHeight
    wrap.scrollTop = maxScrollTop > 0 ? maxScrollTop : 0
  })

  const closeComments = (e) => {
    e?.preventDefault()
    e?.stopPropagation()
    SegmentActions.closeSegmentComment(sid)
  }

  const sendComment = () => {
    if (!(mentionsMarkup?.length > 0)) return
    // catch must come last: chained after then, it would swallow the failure
    // and clear the error in the same chain that set it.
    CommentsActions.sendComment(mentionsMarkup, anonymousComments, originalSid)
      .then(() => {
        setSendCommentError(false)
        setTimeout(() => {
          if (commentInputRef.current) setMentionsInputValue('')
        })
      })
      .catch(() => setSendCommentError(true))
  }

  const deleteComment = () =>
    CommentsActions.deleteComment(comments[comments.length - 1].id, originalSid)

  const resolveThread = () =>
    CommentsActions.resolveThread(originalSid, anonymousComments)
      .then(() => setResolveThreadError(false))
      .catch(() => setResolveThreadError(true))

  const handleChangeMentionsInputValue = (
    event,
    newValue,
    newPlainTextValue,
    mentions,
  ) => {
    setMentionsInputValue(newValue)
    setMentionsMarkup(
      mentions.reduce(
        (acc, cur) =>
          acc.replace(`{@${cur.id}||${cur.display}@}`, `{@${cur.id}@}`),
        newValue,
      ),
    )
  }

  const onKeyDown = (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault()
      if (mentionsInputValue) sendComment()
    } else {
      saveDraft()
    }
  }

  // Show the balloon on a whole segment, or only on the first piece of a split
  // one; and only once the segment has been opened for commenting.
  const isFirstOfSplitGroup = !splitted || sid.split('-')[1] === '1'
  if (!isFirstOfSplitGroup || !comments || !openComments || !userInfo)
    return null

  const findUser = (id) => teamUsers?.find((item) => item.uid === id)

  const parseCommentHtml = (text) => {
    const regExp = /{@([0-9]+|team)@}/gm
    if (!regExp.test(text)) return text
    return text.replace(regExp, (match, rawId) => {
      const id = rawId === 'team' ? rawId : parseInt(rawId)
      const user = findUser(id)
      if (!user) return match
      // Names are stored as typed, so they must be escaped before they enter
      // markup rendered with dangerouslySetInnerHTML.
      return `<span contenteditable="false" class="tagging-item" data-id="${escapeHtml(id)}">${escapeHtml(user.first_name)} ${escapeHtml(user.last_name)}</span>`
    })
  }

  const threads = groupIntoThreads(comments)
  const lastComment = comments[comments.length - 1]
  const isLastThreadOpen =
    lastComment && Number(lastComment.message_type) !== MESSAGE_TYPE.resolve
  const commentCount = comments.filter(
    ({message_type}) => Number(message_type) === MESSAGE_TYPE.comment,
  ).length

  const renderComment = (comment, index) => {
    const key = comment.id ?? `comment-${index}`
    if (Number(comment.message_type) === MESSAGE_TYPE.resolve) {
      return (
        <div className={styles.resolved} key={key}>
          <Check size={14} />
          {comment.is_anonymous === 0 ? (
            <span>
              <b>{comment.full_name}</b> marked as resolved
            </span>
          ) : (
            <span>Marked as resolved</span>
          )}
        </div>
      )
    }

    const canDelete =
      lastComment.id === comment.id &&
      comment.uid === userInfo?.user.uid &&
      comment.source_page == config.revisionNumber + 1

    return (
      <div className={styles.card} key={key} data-testid="comment-card">
        <div className={styles.cardHeader}>
          <span className={styles.author} title={comment.full_name}>
            {comment.full_name}
            {comment.is_anonymous !== 1 && (
              <span className={styles.role}>
                {' '}
                {ROLE_BY_SOURCE_PAGE[comment.source_page] ??
                  ROLE_BY_SOURCE_PAGE[3]}
              </span>
            )}
          </span>
          {canDelete && (
            <Button
              type={BUTTON_TYPE.ICON}
              mode={BUTTON_MODE.GHOST}
              size={BUTTON_SIZE.ICON_SMALL}
              onClick={deleteComment}
              title="Delete comment"
            >
              <Trash size={18} />
            </Button>
          )}
        </div>
        <span className={styles.date}>
          {formatPanelDate(
            comment.timestamp ? Number(comment.timestamp) : comment.create_date,
          )}
        </span>
        <p
          className={styles.body}
          dangerouslySetInnerHTML={{
            __html: parseCommentHtml(nl2br(comment.message)),
          }}
        />
      </div>
    )
  }

  const userMentionData =
    teamUsers?.map((user) => ({
      id: user.uid,
      display: `　${user.first_name} ${user.last_name}　`, // eslint-disable-line
    })) ?? []

  const authorLabel = !anonymousComments
    ? userInfo.user.first_name + ' ' + userInfo.user.last_name
    : config.isReview
      ? config.revisionNumber === 2
        ? '2nd pass revisor'
        : 'Revisor'
      : 'Translator'

  return (
    <div className="comment-balloon-outer">
      <SegmentSidePanel
        title="Comments"
        count={commentCount}
        onClose={closeComments}
      >
        {threads.length > 0 && (
          <div className={styles.list}>
            <div className={styles.scroll} ref={wrapRef}>
              {threads.map((thread, index) => {
                const isLast = index === threads.length - 1
                return (
                  <div
                    key={thread.key}
                    className={[
                      styles.thread,
                      thread.resolved && styles.threadResolved,
                    ]
                      .filter(Boolean)
                      .join(' ')}
                    data-testid={
                      thread.resolved ? 'thread-resolved' : 'thread-open'
                    }
                  >
                    {thread.comments.map(renderComment)}
                    {isLast && isLastThreadOpen && (
                      <div className={styles.threadFooter}>
                        {resolveThreadError && (
                          <span className={styles.error}>
                            Oops, the thread could not be resolved. Please try
                            again later.
                          </span>
                        )}
                        <Button
                          type={BUTTON_TYPE.DEFAULT}
                          mode={BUTTON_MODE.OUTLINE}
                          size={BUTTON_SIZE.SMALL}
                          onClick={resolveThread}
                        >
                          <Check size={16} /> Resolve
                        </Button>
                      </div>
                    )}
                  </div>
                )
              })}
            </div>
          </div>
        )}

        <SidePanelSection
          id={`comment-author-${sid}`}
          title={`Comment as ${authorLabel}`}
          label
        >
          <MentionsInput
            inputRef={commentInputRef}
            value={mentionsInputValue}
            onKeyDown={onKeyDown}
            onChange={handleChangeMentionsInputValue}
            placeholder="Write a comment..."
            className="comment-input comment-textarea"
            suggestionsPortalHost={document.body}
          >
            <Mention
              type="user"
              trigger="@"
              data={userMentionData}
              className="tagging-item-textarea"
              markup="{@__id__||__display__@}"
              displayTransform={function (id, display) {
                return display || id
              }}
              onAdd={() => saveDraft()}
              onRemove={() => null}
              isLoading={false}
              appendSpaceOnAdd={false}
            />
          </MentionsInput>
          <div className={styles.composerFooter}>
            <Checkbox
              className={styles.anonymous}
              size={CHECKBOX_SIZE.SMALL}
              onChange={(value) => {
                setAnonymousComments(value)
                commonUtils.addInStorage(localStorageKey, value)
              }}
              label={'Post your comment anonymously'}
              value={
                anonymousComments
                  ? CHECKBOX_STATE.CHECKED
                  : CHECKBOX_STATE.UNCHECKED
              }
            />
            <Button
              type={BUTTON_TYPE.PRIMARY}
              size={BUTTON_SIZE.SMALL}
              onClick={sendComment}
              disabled={!mentionsInputValue}
            >
              Comment
            </Button>
          </div>
          {sendCommentError && (
            <span className={styles.error}>
              Oops, something went wrong. Please try again later.
            </span>
          )}
        </SidePanelSection>
      </SegmentSidePanel>
    </div>
  )
}

export default SegmentCommentsContainer
