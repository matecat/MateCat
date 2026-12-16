import React from 'react'
import {each, forEach, isUndefined, debounce} from 'lodash'
import $ from 'jquery'

import AppDispatcher from '../stores/AppDispatcher'
import SegmentConstants from '../constants/SegmentConstants'
import EditAreaConstants from '../constants/EditAreaConstants'
import SegmentStore from '../stores/SegmentStore'
import {MODAL_KEY, COPY_SOURCE_COOKIE} from '../constants/ModalKeys'
import ModalsActions from './ModalsActions'
import {getGlossaryForSegment} from '../api/getGlossaryForSegment'
import {getGlossaryMatch} from '../api/getGlossaryMatch'
import {deleteGlossaryItem} from '../api/deleteGlossaryItem'
import {addGlossaryItem} from '../api/addGlossaryItem'
import {updateGlossaryItem} from '../api/updateGlossaryItem'
import {approveSegments} from '../api/approveSegments'
import {translateSegments} from '../api/translateSegments'
import {splitSegment} from '../api/splitSegment'
import {copyAllSourceToTarget} from '../api/copyAllSourceToTarget'
import CatToolStore from '../stores/CatToolStore'
import {deleteSegmentIssue as deleteSegmentIssueApi} from '../api/deleteSegmentIssue'
import {REVISE_STEP_NUMBER, SEGMENTS_STATUS} from '../constants/Constants'
import {getSegmentsIssues} from '../api/getSegmentsIssues'
import {getSegmentVersionsIssues} from '../api/getSegmentVersionsIssues'
import {sendSegmentVersionIssueComment} from '../api/sendSegmentVersionIssueComment'
import {getTagProjection} from '../api/getTagProjection'
import {setCurrentSegment} from '../api/setCurrentSegment'
import {setLastSegmentFromLocalStorage} from '../utils/segmentLocalStorage'
import {addNotification} from './notificationActions'
import {updateGlobalWarnings} from './warningActions'
import {addClassToSegment, removeClassToSegment} from './segmentClassActions'
import {getSegmentsQa, startSegmentQACheck} from './segmentQaActions'
import {disableTPOnSegment} from './tagProjectionActions'
import TranslationMatches from '../components/segments/utils/translationMatches'
import {
  cancelOwnBulkWait,
  changedSinceBulkStarted,
  expectOwnBulkCompletions,
  markBulkStarted,
  newBulkRequestId,
  recordOwnBulkCompletion,
} from '../sse/segmentSyncState'
import {
  setStatus,
  setSegmentDisabled,
  setHeaderPercentage,
  hideSegmentHeader,
  setSegmentPropagation,
  modifiedTranslation,
  replaceEditAreaTextContent,
  setChoosenSuggestion,
  setSegmentContributions,
  setSegmentSaving,
  setMutedSegments,
  removeAllMutedSegments,
  activateTab,
  highlightGlossaryTerm,
  addSearchResultToSegments,
  removeSearchResultToSegments,
  qaComponentsetLxqIssues,
  addLexiqaHighlight,
  setSegmentWarnings,
  setSegmentAsTagged,
  setRemoteSegments,
  replaceSegmentRows,
} from './segmentDispatchActions'
import CatToolActions from './CatToolActions'
import OfflineUtils from '../utils/offlineUtils'
import DraftMatecatUtils from '../components/segments/utils/DraftMatecatUtils'
import SegmentUtils from '../utils/segmentUtils'
import {getTranslationMismatches as getTranslationMismatchesApi} from '../api/getTranslationMismatches'
import TextUtils from '../utils/textUtils'
import {TAB} from '../constants/SegmentTabConstants'

// How long a segment waits for its SSE glossary result before it can be
// requested again. Under load the queue is slow, not empty: a short timeout
// re-enqueues the same segment and adds to the load.
// Keep it equal to WorkerClient::USER_REQUEST_TTL_SECONDS: the backend drops a
// request not started within that time. One started just before can still
// answer after the segment was requested again.
export const GLOSSARY_PENDING_TIMEOUT_MS = 60000

/**
 * Segments whose glossary was requested and has not arrived yet, keyed by
 * segment id, valued by the timer that expires the wait.
 *
 * The glossary `_get` POST only acknowledges that the request was queued: the
 * terms arrive later through the SSE `glossary_get` event. A segment stays
 * pending until then, so opening segments while the queue is slow does not
 * enqueue the same request again. The timer frees it if the result never
 * arrives (a worker failure, a lost message).
 */
const pendingGlossaryRequests = new Map()

const isGlossaryPending = (sid) => pendingGlossaryRequests.has(String(sid))

const clearPendingGlossary = (sid) => {
  const key = String(sid)
  clearTimeout(pendingGlossaryRequests.get(key))
  pendingGlossaryRequests.delete(key)
}

const markGlossaryPending = (sid) => {
  clearPendingGlossary(sid)
  const key = String(sid)
  pendingGlossaryRequests.set(
    key,
    setTimeout(
      () => pendingGlossaryRequests.delete(key),
      GLOSSARY_PENDING_TIMEOUT_MS,
    ),
  )
}

const requestGlossary = (sid, source) => {
  markGlossaryPending(sid)
  //Response inside SSE Channel
  getGlossaryForSegment({idSegment: sid, source}).catch(() => {
    // Nothing was queued, so no result will arrive: allow a retry.
    clearPendingGlossary(sid)
    OfflineUtils.failedConnection()
  })
}

// Async-loaded to break circular dependency for static analysis.
let _SegmentsFilterUtil
let _SetTranslationUtil
import('../components/header/cattol/segment_filter/segment_filter').then(
  (m) => {
    _SegmentsFilterUtil = m.default
  },
)
import('../setTranslationUtil').then((m) => {
  _SetTranslationUtil = m
})
const getSegmentsFilterUtil = () => {
  if (!_SegmentsFilterUtil)
    throw new Error('[SegmentActions] SegmentsFilterUtil not loaded yet')
  return _SegmentsFilterUtil
}
const getSetTranslationUtil = () => {
  if (!_SetTranslationUtil)
    throw new Error('[SegmentActions] SetTranslationUtil not loaded yet')
  return _SetTranslationUtil
}

// Segments sent in a single bulk status change request
const BULK_STATUS_CHUNK_SIZE = 100
const MAX_LISTED_SEGMENT_IDS = 20

const listSegmentIds = (ids) =>
  ids.length > MAX_LISTED_SEGMENT_IDS
    ? `${ids.slice(0, MAX_LISTED_SEGMENT_IDS).join(', ')} and ${
        ids.length - MAX_LISTED_SEGMENT_IDS
      } more`
    : ids.join(', ')

const SegmentActions = {
  localStorageCommentsClosed:
    'commentsPanelClosed-' + config.id_job + config.password,
  localStorageReviewPanelClosed:
    'issuePanelClosed-' + config.id_job + config.password,
  pendingQACheck: undefined,
  /********* SEGMENTS *********/
  renderSegments: function (segments, idToOpen) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.RENDER_SEGMENTS,
      segments: segments,
      idToOpen: idToOpen,
    })
  },
  splitSegments: function (oldSid, newSegments, splitGroup, fid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SPLIT_SEGMENT,
      oldSid: oldSid,
      newSegments: newSegments,
      splitGroup: splitGroup,
      fid: fid,
    })
  },
  splitSegment: function (sid, text) {
    SegmentActions.freezingSegments(true)
    splitSegment(sid, text)
      .then(() => {
        SegmentActions.removeAllSegments()
        CatToolActions.onRender({segmentToOpen: sid.split('-')[0]})
      })
      .catch((errors) => {
        var notification = {
          title: 'Error',
          text: errors?.length
            ? errors[0].message
            : 'We got an error, please contact support',
          type: 'error',
        }
        addNotification(notification)
        SegmentActions.freezingSegments(false)
      })
  },
  addSegments: function (segments, where) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ADD_SEGMENTS,
      segments: segments,
      where: where,
    })
  },

  updateAllSegments: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.UPDATE_ALL_SEGMENTS,
    })
  },

  addSearchResultToSegments,
  changeCurrentSearchSegment: function (currentIndex) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ADD_CURRENT_SEARCH,
      currentIndex,
    })
  },
  removeSearchResultToSegments,
  replaceCurrentSearch: function (text) {
    AppDispatcher.dispatch({
      actionType: EditAreaConstants.REPLACE_SEARCH_RESULTS,
      text: text,
    })
  },

  /********** Segment **********/
  setOpenSegment: function (sid, fid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_OPEN_SEGMENT,
      sid: sid,
      fid: fid,
    })
  },

  openSegment: function (sid, wasOriginatedFromBrowserHistory = false) {
    const segment = SegmentStore.getSegmentByIdToJS(sid)
    if (segment) {
      if (segment.splitted && sid.toString().indexOf('-') === -1) {
        this.scrollToSegment(sid + '-1', this.openSegment)
        return
      }
      AppDispatcher.dispatch({
        actionType: SegmentConstants.SCROLL_TO_SEGMENT,
        sid: sid,
      })
      AppDispatcher.dispatch({
        actionType: SegmentConstants.OPEN_SEGMENT,
        sid: sid,
        wasOriginatedFromBrowserHistory,
      })
    } else {
      SegmentActions.removeAllSegments()
      CatToolActions.onRender({
        firstLoad: false,
        segmentToOpen: sid,
      })
    }
  },
  closeSegment: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_SEGMENT,
    })
    this.closeIssuesPanel()
  },
  saveSegmentBeforeClose: function (segment) {
    // An empty target is never saved: leaving it, show again the translation the server holds
    if (!segment.translation && segment.savedTranslation) {
      SegmentActions.restoreSavedTranslation(segment)
      return Promise.resolve()
    }
    if (getSetTranslationUtil().translationIsToSaveBeforeClose(segment)) {
      return getSetTranslationUtil().segmentTranslation(
        segment,
        SEGMENTS_STATUS.DRAFT,
        () => {},
        false,
      )
    } else {
      return Promise.resolve()
    }
  },
  restoreSavedTranslation: function ({sid, savedTranslation}) {
    // The original first, so the store does not count the restored text as a change
    SegmentActions.updateOriginalTranslation(sid, savedTranslation)
    // Through the editor, which stays mounted when the segment closes and keeps its own content
    SegmentActions.replaceEditAreaTextContent(sid, savedTranslation)
  },
  scrollToCurrentSegment() {
    if (SegmentStore.getCurrentSegment())
      this.scrollToSegment(SegmentStore.getCurrentSegment().sid)
  },
  scrollToSegment: function (sid, callback = null) {
    const segment = SegmentStore.getSegmentByIdToJS(sid)
    if (segment) {
      AppDispatcher.dispatch({
        actionType: SegmentConstants.SCROLL_TO_SEGMENT,
        sid: sid,
      })
      if (callback) {
        setTimeout(() => callback.apply(this, [sid]))
      }
    } else {
      SegmentActions.removeAllSegments()
      CatToolActions.onRender({
        firstLoad: false,
        segmentToOpen: sid,
        callbackAfterSegmentsResponse: () =>
          callback && setTimeout(() => callback.apply(this, [sid]), 1000),
      })
    }
  },
  addClassToSegment,

  removeClassToSegment,

  setStatus,

  setRemoteSegments,

  replaceSegmentRows,

  setSegmentDisabled,

  clickOnApprovedButton: function (segment, goToNextUnapproved) {
    // the event click: 'A.APPROVED' i need to specify the tag a and not only the class
    // because of the event is triggered even on download button
    const sid = segment.sid

    const getSegmentRevisionIssues = (segment, revisionNumber) => {
      let issues = []
      if (segment.versions && segment.versions.length > 0) {
        forEach(segment.versions, (version) => {
          if (version.issues && version.issues.length > 0) {
            forEach(version.issues, (issue) => {
              if (issue.revision_number === revisionNumber) {
                issues.push(issue)
              }
            })
          }
        })
      }
      return issues
    }

    const issues = getSegmentRevisionIssues(segment, config.revisionNumber)

    /* If segment is modified and there aren't issues and is not an ICE force to add an Issue.
       If is an ICE we allow to change the translation because is not possible to add an issue
     */

    const mandatoryIssues = CatToolStore.getJobMetadata()?.mandatory_issues

    const currentRevisionKey = `r${config.revisionNumber}`

    const isMandatoryRevisionIssues = Array.isArray(mandatoryIssues)
      ? mandatoryIssues.some(
          (value) => typeof value === 'string' && value === currentRevisionKey,
        )
      : true

    if (
      config.isReview &&
      !segment.splitted &&
      segment.modified &&
      issues.length === 0 &&
      !segment.locked &&
      isMandatoryRevisionIssues
    ) {
      SegmentActions.openIssuesPanel({sid: segment.sid}, true)
      setTimeout(() => SegmentActions.showIssuesMessage(segment.sid, 1))
      return
    }

    SegmentActions.removeClassToSegment(sid, 'modified')

    const afterApproveFn = () => {
      if (goToNextUnapproved) {
        if (segment.revision_number > 1) {
          SegmentActions.openNextApproved()
        } else {
          SegmentActions.gotoNextTranslatedSegment()
        }
      } else {
        SegmentActions.gotoNextSegment(sid)
      }
    }

    const status =
      config.revisionNumber === REVISE_STEP_NUMBER.REVISE1
        ? SEGMENTS_STATUS.APPROVED
        : SEGMENTS_STATUS.APPROVED2
    getSetTranslationUtil().segmentTranslation(segment, status, afterApproveFn)
    // Lock the segment if it's approved in a second pass but was previously approved in first revision
    if (config.revisionNumber > 1) {
      SegmentUtils.removeUnlockedSegment(sid)
    }
  },
  openNextApproved: function (sid) {
    sid = sid || SegmentStore.getCurrentSegmentId()
    const nextApprovedSegment = SegmentStore.getNextSegment({
      current_sid: sid,
      status: SEGMENTS_STATUS.APPROVED,
      revisionNumber: 1,
      autopropagated: true,
    })
    const nextApprovedSegmentInPrevious = SegmentStore.getNextSegment({
      current_sid: -1,
      status: SEGMENTS_STATUS.APPROVED,
      revisionNumber: 1,
      autopropagated: true,
    })
    // find in next segments
    if (nextApprovedSegment) {
      SegmentActions.openSegment(nextApprovedSegment.sid)
    } else {
      if (
        SegmentStore.nextUntranslatedFromServer ||
        nextApprovedSegmentInPrevious
      ) {
        // find in not loaded segments or go to the next approved
        SegmentActions.openSegment(
          SegmentStore.nextUntranslatedFromServer
            ? SegmentStore.nextUntranslatedFromServer
            : nextApprovedSegmentInPrevious.sid,
        )
      }
    }
  },
  /**
   * After User click on Translated or T+>> Button
   * @param segment
   * @param goToNextUntranslated
   */
  clickOnTranslatedButton: function (segment, goToNextUntranslated) {
    SegmentActions.removeClassToSegment(segment.sid, 'modified')
    const afterTranslateFn = () => {
      if (!goToNextUntranslated) {
        SegmentActions.gotoNextSegment() //Others functionality override this function
      } else {
        SegmentActions.gotoNextUntranslatedSegment()
      }
    }

    getSetTranslationUtil().segmentTranslation(
      segment,
      SEGMENTS_STATUS.TRANSLATED,
      afterTranslateFn,
    )
  },

  setHeaderPercentage,

  hideSegmentHeader,

  propagateTranslation: function (segmentId, propagatedSegments, status) {
    const segment = SegmentStore.getSegmentByIdToJS(segmentId)
    if (!segment) return
    if (segment.splitted > 2) return false

    for (var i = 0, len = propagatedSegments.length; i < len; i++) {
      const sid = propagatedSegments[i]
      const segToModify = SegmentStore.getSegmentByIdToJS(sid)
      if (
        segToModify &&
        sid !== segmentId &&
        segment &&
        !segToModify.splitted
      ) {
        SegmentActions.updateOriginalTranslation(sid, segment.translation)
        // The server saved it there too
        SegmentActions.setSavedTranslation(sid, segment.translation)
        SegmentActions.replaceEditAreaTextContent(sid, segment.translation)
        //Tag Projection: disable it if enable
        SegmentActions.setSegmentAsTagged(sid)
        SegmentActions.setStatus(sid, null, status) // now the status, too, is propagated
        SegmentActions.setSegmentPropagation(sid, null, true, segment.sid)
        SegmentActions.modifiedTranslation(sid, false)
      }
      SegmentActions.setAlternatives(sid, undefined)
    }

    SegmentActions.setSegmentPropagation(segmentId, null, false)
    SegmentActions.setAlternatives(segmentId, undefined)
  },

  setSegmentPropagation,
  /*++++++++++  Tag Proj start ++++++++++*/
  startSegmentTagProjection: function (sid) {
    SegmentActions.getSegmentTagsProjection(sid)
      .then(function (response) {
        // Set as Tagged and restore source with taggedText
        SegmentActions.setSegmentAsTagged(sid)
        // Unescape HTML
        let unescapedTranslation = response.data.translation

        // Update target area
        SegmentActions.copyTagProjectionInCurrentSegment(
          sid,
          unescapedTranslation,
        )
        // TODO: Autofill target based on Source Map, rewrite
        //SegmentActions.autoFillTagsInTarget(sid);
      })
      .catch((errors) => {
        if (errors && (errors.length > 0 || !isUndefined(errors.code))) {
          CatToolActions.processErrors(errors, 'getTagProjection')
          SegmentActions.disableTPOnSegment()
          // Set as Tagged and restore source with taggedText
          SegmentActions.setSegmentAsTagged(sid)
          // Add missing tag at the end of the string
          SegmentActions.autoFillTagsInTarget(sid)
        } else {
          SegmentActions.setSegmentAsTagged(sid)
          SegmentActions.autoFillTagsInTarget(sid)
        }
      })
      .finally(function () {
        SegmentActions.startSegmentQACheck()
      })
  },
  startSegmentQACheck,
  /**
   * Tag Projection: get the tag projection for the current segment
   * @returns translation with the Tag projection
   */
  getSegmentTagsProjection: function (sid) {
    const segmentObj = SegmentStore.getSegmentByIdToJS(sid)
    const source = segmentObj.segment
    //Retrieve the chosen suggestion if exist
    let suggestion
    let currentContribution = SegmentStore.getSegmentChoosenContribution(sid)
    // Send the suggestion to Tag Projection only if is > 89% and is not MT
    if (
      !isUndefined(currentContribution) &&
      currentContribution.match !== 'MT' &&
      parseInt(currentContribution.match) > 89
    ) {
      suggestion = currentContribution.translation
    }

    const target = segmentObj.translation
    return getTagProjection({
      action: 'getTagProjection',
      password: config.password,
      id_job: config.id_job,
      source: source,
      target: target,
      source_lang: config.source_code,
      target_lang: config.target_code,
      suggestion: suggestion,
      id_segment: sid,
    })
  },
  changeTagProjectionStatus: function (enabled) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_GUESS_TAGS,
      enabled: enabled,
    })
  },
  /**
   * Disable the Tag Projection, for example after clicking on the Translation Matches
   */
  disableTPOnSegment,
  setSegmentAsTagged,

  setSegmentWarnings,

  updateGlobalWarnings,

  qaComponentsetLxqIssues,
  setChoosenSuggestion,
  addQaCheck: function (sid, data) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_QA_CHECK,
      sid,
      data,
    })
  },
  addLexiqaHighlight,
  selectNextSegmentDebounced: debounce(() => {
    SegmentActions.selectNextSegment()
  }, 100),

  selectNextSegment: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SELECT_SEGMENT,
      sid: sid,
      direction: 'next',
    })
  },
  selectPrevSegmentDebounced: debounce(() => {
    SegmentActions.selectPrevSegment()
  }, 100),
  selectPrevSegment: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SELECT_SEGMENT,
      sid: sid,
      direction: 'prev',
    })
  },
  openSelectedSegment: function () {
    let sid = SegmentStore.getSelectedSegmentId()
    if (sid) {
      this.openSegment(sid)
    }
  },
  copySourceToTarget: function () {
    let currentSegment = SegmentStore.getCurrentSegment()
    SegmentActions.disableTPOnSegment(currentSegment)
    if (currentSegment) {
      let source = currentSegment.segment
      let sid = currentSegment.sid
      // Escape html
      SegmentActions.replaceEditAreaTextContent(sid, source)
      SegmentActions.modifiedTranslation(sid, true)
      SegmentActions.getSegmentsQa(currentSegment)

      if (config.translation_matches_enabled) {
        SegmentActions.setChoosenSuggestion(sid, null)
      }

      if (!config.isReview) {
        var alreadyCopied = false
        $.each(SegmentStore.consecutiveCopySourceNum, function () {
          if (this === sid) alreadyCopied = true
        })
        if (!alreadyCopied) {
          SegmentStore.consecutiveCopySourceNum.push(this.currentSegmentId)
        }
        if (SegmentStore.consecutiveCopySourceNum.length > 2) {
          this.copyAllSources()
        }
      }
    }
  },
  copyAllSources: function () {
    if (!sessionStorage.getItem(COPY_SOURCE_COOKIE)) {
      const props = {
        confirmCopyAllSources: SegmentActions.continueCopyAllSources.bind(this),
        abortCopyAllSources: SegmentActions.abortCopyAllSources.bind(this),
      }

      ModalsActions.showModalComponent(
        MODAL_KEY.COPY_SOURCE,
        props,
        'Copy source to ALL segments',
      )
    } else {
      SegmentStore.consecutiveCopySourceNum = []
    }
  },
  continueCopyAllSources: function () {
    SegmentStore.consecutiveCopySourceNum = []

    SegmentActions.removeAllSegments() //TODO
    document.getElementById('outer').classList.add('loading')

    copyAllSourceToTarget()
      .then(() => {
        CatToolActions.onRender({
          segmentToOpen: SegmentStore.getCurrentSegmentId(),
        })
      })
      .catch((errors) => {
        const notification = {
          title: 'Error',
          text: 'Error copying all sources to target. Try again!',
          type: 'error',
          position: 'bl',
          ...(errors[0]?.message && {
            title: 'Error',
            text: errors[0].message,
            type: 'error',
            position: 'bl',
          }),
        }
        addNotification(notification)
      })
  },
  abortCopyAllSources: function () {
    SegmentStore.consecutiveCopySourceNum = []
  },
  handleClickOnReadOnly: function (segment) {
    const projectCompletionCheck =
      config.project_completion_feature_enabled &&
      !config.isReview &&
      config.job_completion_current_phase == 'revise'
    if (projectCompletionCheck) {
      const showUndo =
        config.chunk_completion_undoable && config.last_completion_event_id

      addNotification({
        uid: 'translate-warning',
        autoDismiss: false,
        dismissable: true,
        position: 'tc',
        text: (
          <>
            All segments are in <b>read-only mode</b> because this job is under
            review.
            {showUndo && (
              <p className="warning-call-to">
                <a
                  href="javascript:void(0);"
                  id="showTranslateWarningMessageUndoLink"
                >
                  Re-Open Job
                </a>
              </p>
            )}
          </>
        ),
        title: 'Warning',
        type: 'warning',
      })
    }
    if (TextUtils.justSelecting('readonly')) return

    const locked = !segment.unlocked && SegmentUtils.isLockedSegment(segment)
    if (locked) {
      SegmentActions.showLockedSegmentModal()
      return
    }

    const isTranslationDisabled = segment?.metadata?.some(
      ({meta_key, meta_value}) =>
        meta_key === 'translation_disabled' && meta_value,
    )

    if (isTranslationDisabled) {
      ModalsActions.showModalComponent(
        MODAL_KEY.CONFIRM_MESSAGE,
        {
          text: 'This segment was disabled by the project owner and cannot be edited.',
          successText: 'Got it',
        },
        'Segment disabled',
      )
      return
    }

    ModalsActions.showModalComponent(MODAL_KEY.ALERT, {
      text: SegmentActions.messageForClickOnReadonly(),
    })
  },

  showLockedSegmentModal: function () {
    ModalsActions.showModalComponent(
      MODAL_KEY.ALERT,
      {
        text: (
          <>
            This segment is locked and shouldn&apos;t be edited. If you really
            need to make a change, click the padlock icon to the left of the
            segment to unlock it.
            <br />
            The project owner will be notified of any edits.
          </>
        ),
      },
      'Locked segment',
    )
  },

  messageForClickOnReadonly: function () {
    const projectCompletionCheck =
      config.project_completion_feature_enabled &&
      !config.isReview &&
      config.job_completion_current_phase == 'revise'
    if (projectCompletionCheck) {
      return 'This job is currently under review. Segments are in read-only mode.'
    }
    return 'This part has not been assigned to you.'
  },
  /******************* EditArea ************/
  modifiedTranslation,
  replaceEditAreaTextContent,

  updateTranslation: function (
    sid,
    translation,
    decodedTranslation,
    tagMap,
    missingTagsInTarget,
    lxqDecodedTranslation,
  ) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.UPDATE_TRANSLATION,
      id: sid,
      translation: translation,
      decodedTranslation,
      tagMap,
      missingTagsInTarget,
      lxqDecodedTranslation,
    })
  },
  /**
   * Set the original translation of a segment.
   * Used to create the revision trackChanges
   * @param sid
   * @param fid
   * @param originalTranslation
   */
  setSavedTranslation: function (sid, translation) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_SAVED_TRANSLATION,
      id: sid,
      translation,
    })
  },
  updateOriginalTranslation: function (sid, originalTranslation) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_SEGMENT_ORIGINAL_TRANSLATION,
      id: sid,
      originalTranslation: originalTranslation,
    })
  },
  updateSource: function (
    sid,
    source,
    decodedSource,
    tagMap,
    lxqDecodedSource,
  ) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.UPDATE_SOURCE,
      id: sid,
      source: source,
      decodedSource,
      tagMap,
      lxqDecodedSource,
    })
  },
  lockEditArea: function (sid, fid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.LOCK_EDIT_AREA,
      fid: fid,
      id: sid,
    })
  },
  unlockEditArea: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.UNLOCK_EDIT_AREA,
      id: sid,
    })
  },
  setFocusOnEditArea: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.FOCUS_EDITAREA,
    })
  },
  autoFillTagsInTarget: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.FILL_TAGS_IN_TARGET,
      sid: sid,
    })
  },
  copyTagProjectionInCurrentSegment(sid, translation) {
    if (!isUndefined(translation) && translation.length > 0) {
      SegmentActions.replaceEditAreaTextContent(sid, translation)
    }
  },
  setSegmentSaving,
  translateAndGoToNext: function () {
    const segment = SegmentStore.getCurrentSegment()
    if (!segment || SegmentUtils.isReadonlySegment(segment)) {
      return
    }
    if (config.isReview) {
      setTimeout(function () {
        SegmentActions.clickOnApprovedButton(segment, false)
      })
    } else {
      if (!segment.tagged) {
        setTimeout(function () {
          SegmentActions.startSegmentTagProjection(segment.sid)
        })
      } else if (segment.translation.trim() !== '') {
        setTimeout(function () {
          SegmentActions.clickOnTranslatedButton(segment, false)
        })
      }
    }
  },
  /************ SPLIT ****************/
  openSplitSegment: function (sid) {
    if (OfflineUtils.offline) {
      ModalsActions.showModalComponent(
        MODAL_KEY.ALERT,
        {
          text: 'Split is disabled in Offline Mode',
        },
        'Split disabled',
      )
      return
    }
    AppDispatcher.dispatch({
      actionType: SegmentConstants.OPEN_SPLIT_SEGMENT,
      sid: sid,
    })
  },
  closeSplitSegment: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_SPLIT_SEGMENT,
    })
  },
  /************ FOOTER ***************/
  registerTab: function (tab, visible, open) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.REGISTER_TAB,
      tab: tab,
      visible: visible,
      open: open,
    })
  },
  setSegmentContributions,
  setSegmentCrossLanguageContributions: function (
    sid,
    fid,
    contributions,
    errors,
  ) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_CL_CONTRIBUTIONS,
      sid: sid,
      fid: fid,
      matches: contributions,
      errors: errors,
    })
  },
  setAlternatives: function (sid, alternatives) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_ALTERNATIVES,
      sid: sid,
      alternatives: alternatives,
    })
  },
  chooseContributionOnCurrentSegment: function (index) {
    const segment = SegmentStore.getCurrentSegment()
    if (segment.contributions) {
      AppDispatcher.dispatch({
        actionType: SegmentConstants.CHOOSE_CONTRIBUTION,
        sid: segment.sid,
        index: index,
      })
    }
  },
  deleteContribution: function (source, target, matchId, sid) {
    TranslationMatches.setDeleteSuggestion(source, target, matchId, sid).then(
      () => {
        AppDispatcher.dispatch({
          actionType: SegmentConstants.DELETE_CONTRIBUTION,
          sid: sid,
          matchId: matchId,
        })
      },
    )
  },
  activateTab,
  closeTabs: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_TABS,
      sid: sid,
      data: null,
    })
  },

  setTabOpen: function (sid, tabName) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_DEFAULT_TAB,
      tabName: tabName,
    })
  },
  getGlossaryForSegment: function ({sid, fid, text, shouldRefresh = false}) {
    if (!CatToolStore.haveKeysGlossary) return

    // refresh segment glossary already included: the terms changed, so a
    // result still pending for the old ones does not cover it
    if (shouldRefresh) {
      const source = DraftMatecatUtils.removePlaceholdersForGlossary(
        DraftMatecatUtils.removeTagsFromText(text),
      )
      if (source && source !== ' ') {
        requestGlossary(sid, source)
      }
      return
    }

    let requestes = [
      {
        sid: sid,
        fid: fid,
        text: text,
      },
    ]
    let nextSegment = SegmentStore.getNextSegment({current_sid: sid})
    if (nextSegment) {
      requestes.push({
        sid: nextSegment.sid,
        fid: nextSegment.fid,
        text: nextSegment.segment,
      })
      let nextSegmentUntranslated = SegmentStore.getNextSegment({
        current_sid: sid,
        status: SEGMENTS_STATUS.UNTRANSLATED,
      })
      if (
        nextSegmentUntranslated &&
        requestes[1].sid != nextSegmentUntranslated.sid
      ) {
        requestes.push({
          sid: nextSegmentUntranslated.sid,
          fid: nextSegmentUntranslated.fid,
          text: nextSegmentUntranslated.segment,
        })
      }
    }

    for (let index = 0; index < requestes.length; index++) {
      let request = requestes[index]
      let segment = SegmentStore.getSegmentByIdToJS(request.sid)
      if (
        segment &&
        request.text &&
        !isGlossaryPending(request.sid) &&
        (typeof segment.glossary === 'undefined' || sid === request.sid)
      ) {
        const source = DraftMatecatUtils.removePlaceholdersForGlossary(
          DraftMatecatUtils.removeTagsFromText(request.text),
        )

        if (source && source !== ' ') {
          requestGlossary(request.sid, source)
        }
      }
    }
  },

  searchGlossary: function ({
    idSegment,
    sentence,
    sourceLanguage,
    targetLanguage,
    isSearchingInTarget,
  }) {
    SegmentStore.isSearchingGlossaryInTarget = isSearchingInTarget
    getGlossaryMatch({
      idSegment,
      sentence,
      sourceLanguage,
      targetLanguage,
    }).catch(() => {
      OfflineUtils.failedConnection()
      SegmentStore.isSearchingGlossaryInTarget = false
    })
  },

  // The SSE stream is down or was restarted: results sent meanwhile are lost,
  // stop waiting for them.
  clearAllPendingGlossaryRequests: () => {
    pendingGlossaryRequests.forEach((timer) => clearTimeout(timer))
    pendingGlossaryRequests.clear()
  },

  // SSE `glossary_get` result
  setGlossaryForSegment: (sid, terms) => {
    clearPendingGlossary(sid)
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_GLOSSARY_TO_CACHE,
      sid: sid,
      glossary: terms,
    })
  },

  setGlossaryForSegmentBySearch: (sid, terms) => {
    SegmentStore.isSearchingGlossaryInTarget = false
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_GLOSSARY_TO_CACHE_BY_SEARCH,
      sid: sid,
      glossary: terms,
    })
  },

  deleteGlossaryItem: function (data) {
    deleteGlossaryItem(data)
      .then(() => {})
      .catch((errors) => {
        if (errors.status === 403) {
          const notification = {
            title: 'Glossary edit failed',
            text: (
              <span>
                This glossary is part of a resource that isn’t enabled for
                updates.
                <br />
                To edit it, open the <b>Settings</b> panel, go to the{' '}
                <b>Translation memory & glossary</b> tab, and enable the{' '}
                <b>“Update”</b> checkbox next to the resource name.
              </span>
            ),
            type: 'warning',
            position: 'bl',
          }
          addNotification(notification)
        } else {
          OfflineUtils.failedConnection()
        }

        AppDispatcher.dispatch({
          actionType: SegmentConstants.ERROR_CHANGE_GLOSSARY,
        })
      })
  },

  deleteGlossaryFromCache: (sid, term) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SHOW_FOOTER_MESSAGE,
      sid: sid,
      message: {
        title: 'Termbase',
        text: 'A termbase entry has been deleted',
      },
    })
    AppDispatcher.dispatch({
      actionType: SegmentConstants.DELETE_FROM_GLOSSARY,
      sid: sid,
      term,
    })
  },
  errorDeleteGlossaryFromCache: (sid, error) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SHOW_FOOTER_MESSAGE,
      sid: sid,
      message: {
        title: 'Termbase',
        text: error.message ? error.message : `Error code: ${error.code}`,
        type: 'error',
      },
    })
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ERROR_DELETE_FROM_GLOSSARY,
      sid: sid,
      error,
    })
  },

  addGlossaryItem: function (data) {
    const sid = data.id_segment
    addGlossaryItem(data)
      .then(() => {})
      .catch((errors) => {
        if (errors.status === 403) {
          const notification = {
            title: 'Termbase edit failed',
            text: (
              <span>
                This Termbase is part of a resource that isn’t enabled for
                updates.
                <br />
                To edit it, open the <b>Settings</b> panel, go to the{' '}
                <b>Translation memory & Termbase</b> tab, and enable the{' '}
                <b>“Update”</b> checkbox next to the resource name.
              </span>
            ),
            type: 'warning',
            position: 'bl',
          }
          addNotification(notification)
        } else if (errors.length > 0) {
          AppDispatcher.dispatch({
            actionType: SegmentConstants.SHOW_FOOTER_MESSAGE,
            sid: sid,
            message: {
              title: 'Termbase',
              text: errors[0].message,
              type: 'error',
            },
          })
        } else {
          OfflineUtils.failedConnection()
        }

        AppDispatcher.dispatch({
          actionType: SegmentConstants.ERROR_CHANGE_GLOSSARY,
        })
      })
  },
  addGlossaryItemToCache: (sid, payload) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ADD_GLOSSARY_ITEM,
      sid: sid,
      payload,
    })
  },
  errorAddGlossaryItemToCache: (sid, error) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SHOW_FOOTER_MESSAGE,
      sid: sid,
      message: {
        title: 'Termbase',
        text: error.message ? error.message : `Error code: ${error.code}`,
        type: 'error',
      },
    })
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ERROR_ADD_GLOSSARY_ITEM,
      sid: sid,
      error,
    })
  },
  updateGlossaryItem: function (data) {
    updateGlossaryItem(data)
      .then(() => {})
      .catch((errors) => {
        if (errors.status === 403) {
          const notification = {
            title: 'Glossary edit failed',
            text: (
              <span>
                This glossary is part of a resource that isn’t enabled for
                updates.
                <br />
                To edit it, open the <b>Settings</b> panel, go to the{' '}
                <b>Translation memory & glossary</b> tab, and enable the{' '}
                <b>“Update”</b> checkbox next to the resource name.
              </span>
            ),
            type: 'warning',
            position: 'bl',
          }
          addNotification(notification)
        } else {
          OfflineUtils.failedConnection()
        }

        AppDispatcher.dispatch({
          actionType: SegmentConstants.ERROR_CHANGE_GLOSSARY,
        })
      })
  },

  updateglossaryCache: (sid, payload) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CHANGE_GLOSSARY,
      sid: sid,
      payload,
    })
  },
  errorUpdateglossaryCache: (sid, error) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SHOW_FOOTER_MESSAGE,
      sid: sid,
      message: {
        title: 'Termbase',
        text: error.message ? error.message : `Error code: ${error.code}`,
        type: 'error',
      },
    })
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ERROR_CHANGE_GLOSSARY,
      sid: sid,
      error,
    })
  },

  copyGlossaryItemInEditarea: function (glossaryTranslation, segment) {
    AppDispatcher.dispatch({
      actionType: EditAreaConstants.COPY_GLOSSARY_IN_EDIT_AREA,
      segment: segment,
      glossaryTranslation: glossaryTranslation,
    })
  },

  setTabIndex: function (sid, tab, index) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ADD_TAB_INDEX,
      sid: sid,
      tab: tab,
      data: index,
    })
  },

  openConcordance: function (sid, currentSelectedText, inTarget) {
    SegmentActions.activateTab(sid, 'concordances')
    SegmentActions.findConcordance(sid, {
      text: currentSelectedText,
      inTarget: inTarget,
    })
  },

  findConcordance: function (sid, data) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.FIND_CONCORDANCE,
      sid: sid,
      data: data,
    })
  },

  getContributions: function (sid, multiMatchLangs, force) {
    TranslationMatches.getContributionsWithPrefetch({
      sid,
      crossLanguageSettings: multiMatchLangs,
      force,
    })
  },

  getContribution: function (sid, multiMatchLangs, force) {
    TranslationMatches.getContribution({
      sid,
      crossLanguageSettings: multiMatchLangs,
      force,
    })
  },

  getContributionsSuccess: function (data, sid) {
    TranslationMatches.processContributions(data, sid)
  },

  setConcordanceResult: function (sid, data) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CONCORDANCE_RESULT,
      sid: sid,
      matches: data.matches,
    })
  },

  modifyTabVisibility: function (tabName, visible) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.MODIFY_TAB_VISIBILITY,
      tabName: tabName,
      visible: visible,
    })
  },

  /************ Revise ***************/
  showSelection: function (sid, data) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SHOW_SELECTION,
      sid: sid,
      data: data,
    })
  },

  openIssuesPanel: function (data, openSegment) {
    const segment = SegmentStore.getSegmentByIdToJS(data.sid)
    const canOpenSegment =
      segment && segment.status !== 'NEW' && segment.status !== 'DRAFT'
    if (segment && !canOpenSegment) {
      return false
    }
    localStorage.setItem(this.localStorageReviewPanelClosed, false)
    window.dispatchEvent(new Event('resize'))
    // Only bring the segment into view when it is not already open. Both
    // openSegment() and scrollToSegment() scroll the row to 'start', and the
    // file header is sticky at that offset, so scrolling a segment the user is
    // already working in pushes it underneath the header for no reason.
    if (data && openSegment && !segment?.opened) {
      SegmentActions.openSegment(data.sid)
    }
    AppDispatcher.dispatch({
      actionType: SegmentConstants.OPEN_ISSUES_PANEL,
      data: data,
    })
  },

  closeIssuesPanel: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_ISSUES_PANEL,
    })
    localStorage.setItem(this.localStorageReviewPanelClosed, true)
  },

  closeSegmentIssuePanel: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_ISSUES_PANEL,
      sid: sid,
    })
    localStorage.setItem(this.localStorageReviewPanelClosed, true)
    this.scrollToSegment(sid)
  },

  showIssuesMessage: function (sid, type) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SHOW_ISSUE_MESSAGE,
      sid: sid,
      data: type,
    })
  },

  getSegmentVersionsIssues: function (segmentId) {
    const segment = SegmentStore.getSegmentByIdToJS(segmentId)
    if (segment) {
      getSegmentVersionsIssues(segmentId)
        .then((response) => {
          SegmentActions.addTranslationIssuesToSegment(
            segmentId,
            response.versions,
          )
        })
        .catch(() => {})
    }
  },

  addPreloadedIssuesToSegment: function () {
    getSegmentsIssues().then((data) => {
      let versionsIssues = {}
      each(data.issues, (issue) => {
        if (!versionsIssues[issue.id_segment]) {
          versionsIssues[issue.id_segment] = []
        }
        versionsIssues[issue.id_segment].push(issue)
      })
      AppDispatcher.dispatch({
        actionType: SegmentConstants.ADD_SEGMENT_PRELOADED_ISSUES,
        versionsIssues: versionsIssues,
      })
    })
  },

  addTranslationIssuesToSegment: function (sid, versions) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.ADD_SEGMENT_VERSIONS_ISSUES,
      sid: sid,
      versions: versions,
    })
  },

  deleteIssue: function (issue, sid) {
    deleteSegmentIssueApi({
      idSegment: sid,
      idIssue: issue.id,
    })
      .then(() => {
        this.getSegmentVersionsIssues(sid)
        CatToolActions.reloadQualityReport()
      })
      .catch(() => {})
  },

  submitIssueComment: (id_segment, id_issue, data) => {
    const promise = sendSegmentVersionIssueComment(id_segment, id_issue, data)
    promise.then(() => {
      SegmentActions.getSegmentVersionsIssues(id_segment)
    })
    return promise
  },

  showApproveAllModalWarnirng: function (segmentIds) {
    SegmentActions.showBulkStatusWarning(
      'It was not possible to approve all segments. There are some segments that have not been translated.',
      segmentIds,
    )
  },
  showTranslateAllModalWarnirng: function (segmentIds) {
    SegmentActions.showBulkStatusWarning(
      'It was not possible to translate all segments.',
      segmentIds,
    )
  },
  showBulkStatusWarning: function (message, segmentIds) {
    const props = {
      text: (
        <>
          <p>{message}</p>
          <p>Segments not saved: {listSegmentIds(segmentIds)}</p>
        </>
      ),
      successText: 'Ok',
      successCallback: function () {
        ModalsActions.onCloseModal()
      },
    }
    ModalsActions.showModalComponent(
      MODAL_KEY.CONFIRM_MESSAGE,
      props,
      'Warning',
    )
  },
  /**
   * Starts waiting for the completion of the bulk status change about to be sent for these segments,
   * one per request. Call it before sending: see expectOwnBulkCompletions.
   *
   * @returns {Promise<boolean>} whether every request reported its completion over the socket
   */
  expectBulkStatusChange: function (segmentsArray) {
    markBulkStarted(segmentsArray)
    return expectOwnBulkCompletions(
      Math.ceil(segmentsArray.length / BULK_STATUS_CHUNK_SIZE),
    )
  },
  approveFilteredSegments: function (segmentsArray, waiter) {
    return SegmentActions.changeFilteredSegmentsStatus(
      segmentsArray,
      (segments, requestId) => approveSegments(segments, {requestId}),
      waiter,
    )
  },
  translateFilteredSegments: function (segmentsArray, waiter) {
    return SegmentActions.changeFilteredSegmentsStatus(
      segmentsArray,
      (segments, requestId) => translateSegments(segments, {requestId}),
      waiter,
    )
  },
  /**
   * Sends the bulk status change in chunks, one after the other, and reports once, at the end, every
   * segment the server left unchanged. `waiter` is the one expectBulkStatusChange returned for it
   * (`promise.waiter`), so a refusal or failure settles this bulk and not the oldest one. `request`
   * gets each chunk with the request_id to send with it.
   *
   * @returns {Promise<Array>} the ids of the segments the server did not change
   */
  changeFilteredSegmentsStatus: async function (
    segmentsArray,
    request,
    waiter,
  ) {
    const unchangeable = []
    try {
      for (let i = 0; i < segmentsArray.length; i += BULK_STATUS_CHUNK_SIZE) {
        const chunk = segmentsArray.slice(i, i + BULK_STATUS_CHUNK_SIZE)
        // Each request has its own id: its bulk_action_completed sends it back
        const response = await request(chunk, newBulkRequestId(waiter))
        const refused = response?.unchangeble_segments ?? []
        unchangeable.push(...refused)
        // The server enqueues no work for a chunk it refused whole, so no completion will come
        if (refused.length >= chunk.length) recordOwnBulkCompletion(waiter)
      }
    } catch (error) {
      // A failed request completes nothing: stop the bulk bar waiting for it
      cancelOwnBulkWait(waiter)
      throw error
    }
    // The footer statistics are not refreshed here: the request only queues the change, and the
    // statistics are right once the worker has committed it (see bulkChangeStatusCallback)
    SegmentActions.checkUnchangebleSegments(unchangeable)
    return unchangeable
  },
  checkUnchangebleSegments: function (segmentIds) {
    if (segmentIds.length > 0) {
      if (!config.isReview) {
        SegmentActions.showTranslateAllModalWarnirng(segmentIds)
      } else {
        SegmentActions.showApproveAllModalWarnirng(segmentIds)
      }
    }
  },
  /**
   * Runs on the bulk_segment_status_change SSE message, which the worker publishes after committing
   * the change: from here the job statistics include it.
   */
  bulkChangeStatusCallback: function (segmentsArray, status) {
    if (segmentsArray.length > 0) {
      CatToolActions.updateFooterStatistics()
      segmentsArray.forEach((item) => {
        var segment = SegmentStore.getSegmentByIdToJS(item)
        if (segment) {
          // A live update applied since the bulk was sent is newer: this tab's own echo of the bulk,
          // read after the commit, or someone else's later change. Keep it
          if (!changedSinceBulkStarted(item))
            SegmentActions.setStatus(item, segment.id_file, status)
          // A draft typed since the bulk was sent stays marked: live sync must not replace it
          const hasDraft =
            segment.modified && segment.translation !== segment.savedTranslation
          if (!hasDraft) SegmentActions.modifiedTranslation(item, false)
          SegmentActions.disableTPOnSegment(segment)
        }
      })
      setTimeout(CatToolActions.reloadSegmentFilter, 500)
    }
  },
  updateSegmentDisabledState: function (sid, disabled) {
    SegmentActions.setSegmentDisabled(sid, disabled)
  },
  toggleSegmentOnBulk: function (sid, fid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.TOGGLE_SEGMENT_ON_BULK,
      fid: fid,
      sid: sid,
    })
  },

  removeSegmentsOnBulk: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.REMOVE_SEGMENTS_ON_BULK,
    })
  },

  setSegmentLocked(segment, fid, unlocked) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_UNLOCKED_SEGMENT,
      fid: fid,
      sid: segment.sid,
      unlocked: unlocked,
    })

    if (!unlocked) {
      SegmentUtils.removeUnlockedSegment(segment.sid)
      if (segment.inBulk) {
        this.toggleSegmentOnBulk(segment.sid, fid)
      }
    } else {
      SegmentUtils.addUnlockedSegment(segment.sid)
      SegmentActions.checkUnlockAllSegmentsModal(segment)
      SegmentActions.openSegment(segment.sid)
    }
  },

  checkUnlockAllSegmentsModal(segment) {
    if (!SegmentUtils.isSecondPassLockedSegment(segment)) {
      SegmentStore.consecutiveUnlockSegments.push(segment.sid)
      if (
        SegmentStore.consecutiveUnlockSegments.length >= 3 &&
        !localStorage.getItem('unlock-segments-modal' + config.id_job)
      ) {
        ModalsActions.showModalComponent(
          MODAL_KEY.UNLOCK_ALL_SEGMENTS,
          {},
          'Unlock all locked segments',
        )
      }
    }
  },

  unlockSegments(segments) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_UNLOCKED_SEGMENTS,
      segments,
    })
    segments.forEach((segmentSid) => {
      SegmentUtils.addUnlockedSegment(segmentSid)
    })
  },

  setBulkSelectionInterval(from, to, fid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_BULK_SELECTION_INTERVAL,
      from: from,
      to: to,
      fid: fid,
    })
  },
  setBulkSelectionSegments(segmentsArray) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_BULK_SELECTION_SEGMENTS,
      segmentsArray: segmentsArray,
    })
  },
  setMutedSegments,
  removeAllMutedSegments,

  openSideSegments() {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.OPEN_SIDE,
    })
  },
  closeSideSegments() {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_SIDE,
    })
  },
  openSegmentComment(sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.OPEN_COMMENTS,
      sid: sid,
    })
    localStorage.setItem(this.localStorageCommentsClosed, false)
  },
  closeSegmentComment(sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CLOSE_COMMENTS,
      sid: sid,
    })
    localStorage.setItem(this.localStorageCommentsClosed, true)
  },
  gotoNextSegment() {
    if (
      getSegmentsFilterUtil().enabled() &&
      getSegmentsFilterUtil().filtering() &&
      getSegmentsFilterUtil().open
    ) {
      getSegmentsFilterUtil().gotoNextSegment(
        SegmentStore.getCurrentSegmentId(),
      )
    } else {
      let next = SegmentStore.getNextSegment()
      if (next) {
        SegmentActions.openSegment(next.sid)
      } else {
        this.closeSegment()
      }
    }
  },
  /**
   * Search for the next translated segment to propose for revision.
   * This function searches in the current UI first, then falls back
   * to invoke the server and eventually reload the page to the new
   * URL.
   *
   */
  gotoNextTranslatedSegment(sid) {
    sid = sid || SegmentStore.getCurrentSegmentId()
    // this is expected behaviour in review
    // change this if we are filtering, go to the next
    // segment, assuming the sample is what we want to revise.
    if (
      getSegmentsFilterUtil().enabled() &&
      getSegmentsFilterUtil().filtering() &&
      getSegmentsFilterUtil().open
    ) {
      getSegmentsFilterUtil().gotoNextTranslatedSegment(sid)
    } else {
      const nextTranslatedSegment = SegmentStore.getNextSegment({
        current_sid: sid,
        status: SEGMENTS_STATUS.TRANSLATED,
        autopropagated: true,
      })
      const nextTranslatedSegmentInPrevious = SegmentStore.getNextSegment({
        current_sid: -1,
        status: SEGMENTS_STATUS.TRANSLATED,
        autopropagated: true,
      })
      // find in next segments
      if (nextTranslatedSegment) {
        SegmentActions.openSegment(nextTranslatedSegment.sid)
      } else if (
        SegmentStore.nextUntranslatedFromServer ||
        nextTranslatedSegmentInPrevious
      ) {
        SegmentActions.openSegment(
          SegmentStore.nextUntranslatedFromServer
            ? SegmentStore.nextUntranslatedFromServer
            : nextTranslatedSegmentInPrevious.sid,
        )
      }
    }
  },
  gotoNextUntranslatedSegment() {
    let next = SegmentStore.getNextUntranslatedSegmentId()
    if (next) SegmentActions.openSegment(next)
  },
  setNextUntranslatedSegmentFromServer(sid) {
    SegmentStore.nextUntranslatedFromServer = sid
  },
  copyFragmentToClipboard: function (fragment, plainText) {
    AppDispatcher.dispatch({
      actionType: EditAreaConstants.COPY_FRAGMENT_TO_CLIPBOARD,
      fragment,
      plainText,
    })
  },
  editAreaChanged: function (sid, isTarget) {
    AppDispatcher.dispatch({
      actionType: EditAreaConstants.EDIT_AREA_CHANGED,
      sid,
      isTarget,
    })
  },
  highlightTags: function (tagId, tagPlaceholder, entityKey, isTarget) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.HIGHLIGHT_TAGS,
      tagId,
      tagPlaceholder,
      entityKey,
      isTarget,
    })
  },
  hideAiAssistant: () => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.HIDE_AI_ASSISTANT,
    })
  },
  characterCounter: ({sid, counter, segmentCharacters, limit}) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CHARACTER_COUNTER,
      sid,
      counter,
      segmentCharacters,
      limit,
    })
  },
  getMoreSegments: (where) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.GET_MORE_SEGMENTS,
      where,
    })
  },
  removeAllSegments: () => {
    SegmentActions.setCurrentSegmentId()
    AppDispatcher.dispatch({
      actionType: SegmentConstants.REMOVE_ALL_SEGMENTS,
    })
  },
  freezingSegments: (isFreezing) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.FREEZING_SEGMENTS,
      isFreezing,
    })
  },
  getSegmentsQa,
  highlightGlossaryTerm,
  helpAiAssistant: ({sid, value}) => {
    SegmentActions.modifyTabVisibility('AiAssistant', true)
    SegmentActions.activateTab(sid, 'AiAssistant')

    setTimeout(() => {
      AppDispatcher.dispatch({
        actionType: SegmentConstants.HELP_AI_ASSISTANT,
        sid,
        value,
      })
    }, 100)
  },
  aiSuggestion: ({sid, suggestion, isCompleted, hasError}) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.AI_SUGGESTION,
      sid,
      suggestion,
      isCompleted,
      hasError,
    })
  },
  setIsCurrentSearchOccurrenceTag: (value) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_IS_CURRENT_SEARCH_OCCURRENCE_TAG,
      value,
    })
  },
  openGlossaryFormPrefill: ({sid, ...filledFields}) => {
    SegmentActions.activateTab(sid, 'glossary')
    AppDispatcher.dispatch({
      actionType: SegmentConstants.OPEN_GLOSSARY_FORM_PREFILL,
      sid,
      ...filledFields,
    })
  },
  focusTags: function (tagsSelected) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.FOCUS_TAGS,
      tagsSelected,
    })
  },
  setCurrentSegment: function (id_segment) {
    if (id_segment == null) return
    setLastSegmentFromLocalStorage(id_segment.toString())
    const requestData = {
      action: 'setCurrentSegment',
      password: config.currentPassword,
      id_segment: id_segment.toString(),
      id_job: config.id_job,
    }
    setCurrentSegment(requestData)
      .then((data) => {
        SegmentActions.setNextUntranslatedSegmentFromServer(data.nextSegmentId)
        const segment = SegmentStore.getSegmentByIdToJS(id_segment)
        if (!segment) return
        if (config.alternativesEnabled) {
          SegmentActions.getTranslationMismatches(id_segment)
        }
      })
      .catch(() => {
        OfflineUtils.failedConnection()
      })
  },
  getTranslationMismatches: function (id_segment) {
    getTranslationMismatchesApi({
      password: config.password,
      id_segment: id_segment.toString(),
      id_job: config.id_job,
    })
      .then((data) => {
        SegmentActions.detectTranslationAlternatives(data, id_segment)
      })
      .catch((errors) => {
        if (errors.length) {
          CatToolActions.processErrors(errors, 'setTranslation')
        } else {
          OfflineUtils.failedConnection()
        }
      })
  },
  detectTranslationAlternatives: function (d, id_segment) {
    let sameContentIndex = -1
    const segmentObj = SegmentStore.getSegmentByIdToJS(id_segment)
    d.data.editable.forEach((item, ind) => {
      if (item.translation === segmentObj.translation) {
        sameContentIndex = ind
      }
    })
    if (sameContentIndex !== -1) d.data.editable.splice(sameContentIndex, 1)

    let sameContentIndex1 = -1
    d.data.not_editable.forEach((item, ind) => {
      //Remove trailing spaces for string comparison
      if (item.translation === segmentObj.translation) {
        sameContentIndex1 = ind
      }
    })
    if (sameContentIndex1 !== -1)
      d.data.not_editable.splice(sameContentIndex1, 1)

    const numAlt = d.data.editable.length + d.data.not_editable.length

    if (numAlt) {
      SegmentActions.setAlternatives(id_segment, d.data)
      SegmentActions.activateTab(id_segment, 'alternatives')
      SegmentActions.setTabIndex(id_segment, 'alternatives', numAlt)
    }
  },
  refreshTagMap: function () {
    SegmentActions.renderSegments(
      SegmentStore._segments.toJS(),
      SegmentStore.getCurrentSegment()?.sid,
    )
    AppDispatcher.dispatch({
      actionType: SegmentConstants.REFRESH_TAG_MAP,
    })
  },
  changeCharactersCounterRules: function () {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.CHANGE_CHARACTERS_COUNTER_RULES,
    })
  },
  setCurrentSegmentId: function (sid) {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.SET_CURRENT_SEGMENT_ID,
      sid,
    })
  },
  laraStylesTab: ({sid, styles}) => {
    SegmentActions.modifyTabVisibility(TAB.LARA_STYLES, true)
    SegmentActions.activateTab(sid, TAB.LARA_STYLES)

    setTimeout(() => {
      AppDispatcher.dispatch({
        actionType: SegmentConstants.LARA_STYLES,
        sid,
        styles,
      })
    }, 100)
  },
  aiAlternativeTab: ({sid, text}) => {
    SegmentActions.modifyTabVisibility(TAB.AI_ALTERNATIVES, true)
    SegmentActions.activateTab(sid, TAB.AI_ALTERNATIVES)

    setTimeout(() => {
      AppDispatcher.dispatch({
        actionType: SegmentConstants.AI_ALTERNATIVES,
        sid,
        text,
      })
    }, 100)
  },
  aiFeedbackTab: ({sid}) => {
    SegmentActions.modifyTabVisibility(TAB.AI_FEEDBACK, true)
    SegmentActions.activateTab(sid, TAB.AI_FEEDBACK)

    setTimeout(() => {
      AppDispatcher.dispatch({
        actionType: SegmentConstants.AI_FEEDBACK,
        sid,
      })
    }, 100)
  },
  aiAlternativeSuggestion: ({sid, data}) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.AI_ALTERNATIVES_SUGGESTION,
      sid,
      data,
    })
  },
  aiFeedbackSuggestion: ({sid, data}) => {
    AppDispatcher.dispatch({
      actionType: SegmentConstants.AI_FEEDBACK_SUGGESTION,
      sid,
      data,
    })
  },
}

export default SegmentActions
