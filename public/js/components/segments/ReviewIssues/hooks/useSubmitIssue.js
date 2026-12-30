import {useCallback, useRef, useState} from 'react'
import SegmentActions from '../../../../actions/SegmentActions'
import CatToolActions from '../../../../actions/CatToolActions'
import CommonUtils from '../../../../utils/commonUtils'
import SegmentUtils from '../../../../utils/segmentUtils'
import {setTranslation} from '../../../../api/setTranslation'
import {editSegmentIssue} from '../../../../api/editSegmentIssue/editSegmentIssue'
import {sendSegmentVersionIssue} from '../../../../api/sendSegmentVersionIssue'
import {
  REVISE_STEP_NUMBER,
  SEGMENTS_STATUS,
} from '../../../../constants/Constants'
import {buildIssuePayload} from '../issueUtils'

const ISSUE_LIMIT_ERROR_CODE = -2000

const getApprovedStatus = () =>
  config.revisionNumber === REVISE_STEP_NUMBER.REVISE1
    ? SEGMENTS_STATUS.APPROVED
    : SEGMENTS_STATUS.APPROVED2

/**
 * A segment gets an issue only once approved in the current revision phase:
 * one that is not is approved first.
 */
const needsApproval = (segment) =>
  segment.revision_number !== config.revisionNumber ||
  ![SEGMENTS_STATUS.APPROVED, SEGMENTS_STATUS.APPROVED2].includes(
    segment.status?.toUpperCase(),
  )

/**
 * Approves the segment when needed, then files the issue, or saves the edit of
 * `editingIssue`.
 *
 * @param {object} options
 * @param {object} options.segment
 * @param {number} options.version version the issue is filed against
 * @param {object|null} options.selection text selected in the target
 * @param {object|undefined} options.editingIssue
 * @param {(issueId: number) => void} options.onSuccess
 * @returns {{submitIssue: Function, isSubmitting: boolean}}
 */
export const useSubmitIssue = ({
  segment,
  version,
  selection,
  editingIssue,
  onSuccess,
}) => {
  const [isSubmitting, setIsSubmitting] = useState(false)
  // A ref as well as the state: two submits in the same tick (a click and a
  // keyboard shortcut) both read the state before it re-renders.
  const isSubmittingRef = useRef(false)

  const latestRef = useRef()
  latestRef.current = {segment, version, selection, editingIssue, onSuccess}

  const finish = () => {
    isSubmittingRef.current = false
    setIsSubmitting(false)
  }

  const handleError = (response) => {
    if (response?.errors?.[0]?.code === ISSUE_LIMIT_ERROR_CODE) {
      CatToolActions.processErrors(response.errors, 'createIssue')
    } else {
      CommonUtils.genericErrorAlertMessage()
    }
    finish()
  }

  const submitIssue = useCallback(async (category, severity) => {
    if (isSubmittingRef.current) return
    isSubmittingRef.current = true
    setIsSubmitting(true)

    const {segment, version, selection, editingIssue, onSuccess} =
      latestRef.current

    try {
      let issueVersion = version
      if (needsApproval(segment)) {
        const approved = {...segment, status: getApprovedStatus()}
        const response = await setTranslation(
          SegmentUtils.createSetTranslationRequest(approved),
        )
        issueVersion = response.translation.version_number
        SegmentActions.setStatus(segment.sid, segment.id_file, approved.status)
        SegmentActions.addClassToSegment(segment.sid, 'modified')
      }

      const issueDetails = buildIssuePayload({
        category,
        severity,
        version: issueVersion,
        selection,
        isSplitPart: Boolean(segment.splitted),
      })
      const request = editingIssue ? editSegmentIssue : sendSegmentVersionIssue
      const data = await request({
        idSegment: segment.original_sid ?? segment.sid,
        issueDetails,
        issueId: editingIssue?.id,
      })

      SegmentActions.getSegmentVersionsIssues(segment.sid)
      CatToolActions.reloadQualityReport()
      finish()
      onSuccess?.(data.issue.id)
    } catch (error) {
      handleError(error)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return {submitIssue, isSubmitting}
}
