import React from 'react'
import AppDispatcher from '../stores/AppDispatcher'
import SegmentConstants from '../constants/SegmentConstants'
import SegmentStore from '../stores/SegmentStore'
import SegmentActions from '../actions/SegmentActions'
import CatToolActions from '../actions/CatToolActions'
import SearchUtils from '../components/header/cattol/search/searchUtils'
import {splittedTranslationPlaceholder} from '../constants/Constants'
import {isSegmentSavePending} from '../setTranslationUtil'
import {fromDraftTranslation} from '../utils/segmentText/draftTagTextCompat'
import {getSegments} from '../api/getSegments'
import {removeNotification} from '../actions/notificationActions'
import {
  Button,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../components/common/Button/Button'
import {
  getLastAsOf,
  recordAsOf,
  hasOwnOrigin,
  recordOwnBulkCompletionOf,
  getApplySeq,
  markApplied,
  changedSince,
  clearApplied,
} from './segmentSyncState'
import {markRemoteUpdate, resetRemoteUpdates} from './remoteUpdates'

/**
 * Keeps the segments of this tab in step with the writes made in other tabs of the same job, from
 * the segments_updated and segment_issues_updated socket events. See the contract in
 * MateCat-docs frontend/work_in_progress/2026-12-03-realtime-segment-sync-socket-contract.md.
 */

const FOOTER_REFRESH_MS = 1000
const ISSUES_REFRESH_MS = 500

// Remote states held back because the user was working on the segment, by whole segment id
const pending = new Map()
let coEditingNoticeShown = false
let ownUid = null

export const setOwnUid = (uid) => {
  ownUid = uid == null ? null : Number(uid)
}

/** Whether the event belongs to the chunk open in this page. */
export const isForOpenChunk = (event, pageConfig = config) =>
  Number(event?.id_job) === Number(pageConfig.id_job) &&
  // job_last_segment is not compared: config.last_job_segment is set only once files-info has
  // loaded, and the first segment alone already tells the chunks of a job apart
  Number(event?.job_first_segment) === Number(pageConfig.first_job_segment)

const wholeSegmentId = (sid) => String(sid).split('-')[0]

// TEMPORARY, see draftTagTextCompat.js: a segment read here gets the text a page load would give it
const fromServer = (segment) => ({
  ...segment,
  translation: fromDraftTranslation(segment.translation),
})

/**
 * The store segments that make up the whole segment `sid`: itself, or the parts of a split segment.
 */
const findParts = (sid) => {
  const group = SegmentStore.getSegmentsSplitGroup(sid)
  if (group && group.length > 0) return group
  const segment = SegmentStore.getSegmentByIdToJS(sid)
  return segment ? [segment] : []
}

// The editor writes what the user types to the store within 100ms (a debounced updateTranslation),
// which marks the segment modified while its text differs from the saved one
const hasUnsavedText = (part) =>
  Boolean(part.modified) && part.translation !== part.savedTranslation

/**
 * Whether the user has work in this store segment that a remote state would overwrite. Being open
 * is not enough: the search, for one, opens the segment of each result without anything typed in it.
 * In an open segment an emptied target is part of an edit in progress; in a closed one it is never
 * saved, so it would hold every remote state back for good.
 */
const isBusy = (part) =>
  isSegmentSavePending(part.sid) ||
  (part.opened
    ? hasUnsavedText(part)
    : hasUnsavedText(part) && part.translation !== '')

/**
 * Decides what to do with each segment of a segments_updated event, without touching the store.
 *
 * @returns {{apply: Array, held: Array, ownWhileBusy: Array}} each item is {sid, segment, parts}.
 *   held: another writer's state on a segment the user is working on. ownWhileBusy: the tab's own committed write on a segment the user is
 *   still on, which is not applied but whose as_of must be kept (see handleSegmentsUpdated).
 */
const planSegmentsUpdate = (event) => {
  const plan = {apply: [], held: [], ownWhileBusy: []}
  const own = hasOwnOrigin(event.origin)
  for (const segment of event.segments ?? []) {
    const sid = wholeSegmentId(segment.sid)
    const parts = findParts(sid)
    if (parts.length === 0) continue
    const last = getLastAsOf(sid)
    if (last && event.as_of <= last) continue
    const item = {sid, segment, parts}
    if (parts.some(isBusy)) {
      // The tab's own write is never a conflict: it is the committed state of what the user typed
      if (own) {
        plan.ownWhileBusy.push(item)
      } else {
        plan.held.push(item)
      }
      continue
    }
    plan.apply.push(item)
  }
  return plan
}

/**
 * The store updates for one whole segment, or null when the remote state cannot be mapped onto the
 * parts this tab holds: the split points changed in the other tab, and the next load fixes them.
 */
const toStoreUpdates = ({segment, parts}) => {
  const revisionNumber = segment.revision_number ?? null
  const translation = segment.translation ?? ''
  if (parts.length === 1 && !parts[0].splitted) {
    // Split in the other tab, whole here: the marker must never reach this tab's editor
    if (translation.includes(splittedTranslationPlaceholder)) return null
    return [
      {
        sid: parts[0].sid,
        translation,
        state: {
          status: segment.status,
          revisionNumber,
          autopropagatedFrom: Number(segment.autopropagated_from) || 0,
        },
      },
    ]
  }
  const translations = translation.split(splittedTranslationPlaceholder)
  if (translations.length !== parts.length) return null
  const statuses = segment.target_chunk_lengths?.statuses ?? []
  return parts.map((part, i) => ({
    sid: part.sid,
    translation: translations[i] ?? '',
    state: {status: statuses[i] ?? segment.status, revisionNumber},
  }))
}

/**
 * Applies the items that map onto this tab's segments, in one store update.
 *
 * @returns {Array} the items applied
 */
const applyItems = (items) => {
  const applied = []
  const updates = []
  items.forEach((item) => {
    const itemUpdates = toStoreUpdates(item)
    if (!itemUpdates) return
    applied.push(item)
    updates.push(...itemUpdates)
  })
  if (updates.length > 0) SegmentActions.setRemoteSegments(updates)
  applied.forEach(({sid}) => markApplied(sid))
  return applied
}

// The writes that mark a closed segment as changed by someone else. A pre-translation and a bulk
// status change touch many segments at once: marking each of them would say nothing
const MARKED_ACTIONS = new Set([
  'set_translation',
  'propagation',
  'copy_source_to_target',
  'replace_all',
  'undo_replace_all',
])

/** Who made a remote change, as the remote update indicator tells it. */
const changedBy = (actor) => {
  if (actor && ownUid !== null && Number(actor.uid) === ownUid) {
    return {by: 'self'}
  }
  if (actor?.full_name) return {by: 'user', name: actor.full_name}
  return {by: 'other'}
}

// Split segments are not marked: their parts are rendered under their own ids
const canMark = (parts) =>
  parts.length === 1 && !parts[0].splitted && !parts[0].opened

/**
 * What a remote state changes on a closed segment, read from its parts before the state was
 * applied, or null when nothing the user sees has changed.
 */
const describeChange = ({segment, parts}) => {
  if (!canMark(parts)) return null
  const [part] = parts
  const statusChanged =
    String(part.status ?? '').toUpperCase() !==
    String(segment.status ?? '').toUpperCase()
  const translationChanged =
    (segment.translation ?? '') !==
    (part.savedTranslation ?? part.translation ?? '')
  if (!statusChanged && !translationChanged) return null
  return {
    status: statusChanged ? {from: part.status, to: segment.status} : null,
    translationChanged,
  }
}

const markChanged = (items, details) =>
  items.forEach((item) => {
    const change = describeChange(item)
    if (change) markRemoteUpdate(item.sid, {...change, ...details})
  })

// The TM analysis writes with no actor; a user who is not logged in has no actor either
const isPreTranslation = (event) => event.action === 'tm_analysis'

const notifyCoEditing = (event) => {
  if (coEditingNoticeShown || isPreTranslation(event)) return
  if (ownUid !== null && Number(event.actor?.uid) === ownUid) return
  coEditingNoticeShown = true
  CatToolActions.addNotification({
    uid: 'co-editing-in-progress',
    title: 'Co-editing in progress',
    text: "Someone else is working on this link. You'll see their changes live, and we'll alert you if they edit a segment you're working on.",
    type: 'info',
    autoDismiss: false,
  })
}

const conflictUid = (sid) => 'remote-change-' + sid

const CONFLICT_LEAD = {
  other: "Someone else has just changed the segment you're working on.",
  sameUser: 'This segment has just been changed in another tab.',
  preTranslation: 'This segment has just been pre-translated.',
  offline: 'This segment was changed while you were offline.',
}

/** Who made the change that conflicts with the user's work, as the conflict notice tells it. */
const conflictKind = (event) => {
  if (isPreTranslation(event)) return 'preTranslation'
  if (ownUid !== null && Number(event.actor?.uid) === ownUid) return 'sameUser'
  return 'other'
}

/** The opening sentence of the conflict notice: names the other user when the event does. */
const conflictLead = (kind, actorName) =>
  kind === 'other' && actorName
    ? `${actorName} has just changed the segment you're working on.`
    : CONFLICT_LEAD[kind]

const notifyConflict = (kind, sid, actorName) => {
  CatToolActions.addNotification({
    uid: conflictUid(sid),
    title: 'Conflicting edit on this segment',
    // Inline content only: the notification renders the text inside a <p>
    text: (
      <>
        {conflictLead(kind, actorName)} Load the new version to continue from
        it. Your unsaved changes to this segment will be lost.
        <span className="notification-item-actions">
          <Button
            type={BUTTON_TYPE.PRIMARY}
            size={BUTTON_SIZE.SMALL}
            // The shared button leaves the tab order by default
            tabIndex={0}
            onClick={() => loadLatestVersion(sid)}
          >
            Load new version
          </Button>
        </span>
      </>
    ),
    type: 'warning',
    autoDismiss: false,
  })
}

const notifySearchStale = () => {
  if (!SearchUtils.searchOpen) return
  CatToolActions.addNotification({
    uid: 'search-results-stale',
    title: 'Search results may be out of date',
    text: 'Text in this job has just been replaced elsewhere. Run the search again to see the current results.',
    type: 'warning',
  })
}

let qualityReportTimer = null

/** One quality report reload for a burst of issue events, whatever segments they name. */
const reloadQualityReportSoon = () => {
  clearTimeout(qualityReportTimer)
  qualityReportTimer = setTimeout(() => {
    qualityReportTimer = null
    CatToolActions.reloadQualityReport()
  }, ISSUES_REFRESH_MS)
}

let footerTimer = null
const refreshStatisticsSoon = () => {
  if (footerTimer) return
  footerTimer = setTimeout(() => {
    footerTimer = null
    CatToolActions.updateFooterStatistics()
    CatToolActions.reloadSegmentFilter()
  }, FOOTER_REFRESH_MS)
}

/** Keeps a remote state back until the user leaves the segment, unless a newer one is held. */
const holdBack = (sid, segment, asOf, kind) => {
  const previous = pending.get(sid)
  if (previous && previous.asOf >= asOf) return false
  pending.set(sid, {segment, asOf, kind})
  return true
}

export const handleSegmentsUpdated = (message) => {
  if (!isForOpenChunk(message)) return
  const event = {...message, segments: message.segments?.map(fromServer)}
  const own = hasOwnOrigin(event.origin)
  const plan = planSegmentsUpdate(event)
  const applied = applyItems(plan.apply)
  if (!own && MARKED_ACTIONS.has(event.action)) {
    markChanged(applied, {...changedBy(event.actor), action: event.action})
  }
  applied.forEach(({sid}) => {
    recordAsOf(sid, event.as_of)
    pending.delete(sid)
    // A notice may still offer an older held state: what is on screen now is newer
    removeNotification({uid: conflictUid(sid)})
  })
  plan.apply
    .filter((item) => !applied.includes(item))
    .forEach(({sid}) =>
      reloadSplitSegment(sid, event.as_of, conflictKind(event)),
    )
  // Read after the tab's own commit, so newer than any remote state read before it: keeping its
  // as_of stops such a state, held back meanwhile, from replacing the saved text when the user leaves
  plan.ownWhileBusy.forEach(({sid}) => recordAsOf(sid, event.as_of))
  // The notice tells about the state that is held: an older event arriving late leaves it alone
  plan.held.forEach(({sid, segment}) => {
    const kind = conflictKind(event)
    if (holdBack(sid, segment, event.as_of, kind))
      notifyConflict(kind, sid, event.actor?.full_name)
  })
  if (own) {
    // A save refreshed the statistics from its own response. The other actions, propagation for
    // one, are written by a worker after that response, so only their echo brings fresh numbers
    // Even when none of the segments it wrote is loaded here: the totals still changed
    if (event.action !== 'set_translation' && event.segments?.length > 0) {
      refreshStatisticsSoon()
    }
    return
  }
  notifyCoEditing(event)
  if (event.action === 'replace_all' || event.action === 'undo_replace_all') {
    notifySearchStale()
  }
  if (plan.apply.length > 0) refreshStatisticsSoon()
}

/**
 * Applies the remote states held back while the user worked on a segment, once the user has left
 * it. A save the user made meanwhile is newer and wins: its as_of is the floor.
 */
export const flushPending = () => {
  const ready = []
  for (const [sid, {segment, asOf, kind}] of pending) {
    const last = getLastAsOf(sid)
    const parts = findParts(sid)
    if ((last && asOf <= last) || parts.length === 0) {
      pending.delete(sid)
      // The user's own later save won: there is no other version left to load
      removeNotification({uid: conflictUid(sid)})
      continue
    }
    if (parts.some(isBusy)) continue
    ready.push({sid, segment, parts, asOf, kind})
    pending.delete(sid)
  }
  const applied = applyItems(ready)
  applied.forEach(({sid, asOf}) => {
    recordAsOf(sid, asOf)
    // The notice offered to load this version: it is on screen now
    removeNotification({uid: conflictUid(sid)})
  })
  ready
    .filter((item) => !applied.includes(item))
    .forEach(({sid, asOf, kind}) => reloadSplitSegment(sid, asOf, kind))
  if (applied.length > 0) refreshStatisticsSoon()
}

const RESYNC_STEP = 40
const LOAD_STEP = 10
const SAVE_WAIT_MS = 200
const SAVE_WAIT_ATTEMPTS = 50

/**
 * Resolves true once no save of these parts is queued or on its way, false if one still is after
 * about ten seconds: reading then would let that save commit over what was just shown.
 */
const waitForSaves = (parts) =>
  new Promise((resolve) => {
    let attempts = 0
    const check = () => {
      if (!parts.some((part) => isSegmentSavePending(part.sid))) {
        resolve(true)
      } else if (++attempts >= SAVE_WAIT_ATTEMPTS) {
        resolve(false)
      } else {
        setTimeout(check, SAVE_WAIT_MS)
      }
    }
    check()
  })

const loading = new Set()

/**
 * The whole segment `sid` as the server holds it now, or undefined, with the as_of of the read.
 *
 * @returns {Promise<{segment: (Object|undefined), asOf: (string|undefined)}>}
 */
const fetchSegment = async (sid) => {
  const response = await getSegments({
    jid: config.id_job,
    password: config.password,
    step: LOAD_STEP,
    segment: sid,
    where: 'center',
  })
  const segment = Object.values(response?.data?.files ?? {})
    .flatMap((file) => file.segments ?? [])
    .find((item) => wholeSegmentId(item.sid) === sid)
  return {segment: segment && fromServer(segment), asOf: response?.data?.as_of}
}

/**
 * Replaces the rows of a segment split or merged in another tab: a remote state cannot be mapped
 * onto parts this tab no longer shares. A segment that was open stays open, on its first part.
 */
const replaceRows = (sid, segment, parts) => {
  const wasOpen = parts.some((part) => part.opened)
  SegmentActions.replaceSegmentRows(sid, segment)
  markApplied(sid)
  if (wasOpen) SegmentActions.openSegment(findParts(sid)[0]?.sid ?? sid)
}

/** Reads the segment again and replaces its rows, when its split points changed elsewhere. */
// A reload asked for while another read of the same segment is on its way: that read may predate the
// change, so it runs again once the read is done
const reloadAgain = new Map()

/** Ends a read of `sid`, whichever function owned it, and runs the reload queued meanwhile. */
const finishRead = (sid) => {
  loading.delete(sid)
  const again = reloadAgain.get(sid)
  if (!again) return
  reloadAgain.delete(sid)
  reloadSplitSegment(sid, again.asOf, again.kind)
}

const reloadSplitSegment = async (sid, asOf, kind) => {
  if (loading.has(sid)) {
    reloadAgain.set(sid, {asOf, kind})
    return
  }
  loading.add(sid)
  try {
    const seq = getApplySeq()
    const heldAtStart = pending.get(sid)
    const {segment, asOf: readAsOf} = await fetchSegment(sid)
    const parts = findParts(sid)
    // A newer state reached the store while reading: the read must not put the older one back
    if (!segment || parts.length === 0 || changedSince(sid, seq)) return
    // The read is at least as new as the event that asked for it
    const latest = [asOf, readAsOf].filter(Boolean).sort().pop()
    if (parts.some(isBusy)) {
      // The user started working on it meanwhile: let the notice offer it. Without any as_of (an
      // older server) nothing is held back, since a later save of the user's could not be told from it
      if (!latest || holdBack(sid, segment, latest, kind))
        notifyConflict(kind, sid)
      return
    }
    replaceRows(sid, segment, parts)
    recordAsOf(sid, latest)
    // A state held back while reading may be newer than the read: keep it, with its notice
    if (pending.get(sid) === heldAtStart) {
      pending.delete(sid)
      removeNotification({uid: conflictUid(sid)})
    }
    refreshStatisticsSoon()
  } catch (error) {
    // The next page load shows the new split points
    console.error('Could not reload a segment split in another tab', error)
  } finally {
    finishRead(sid)
  }
}

/**
 * The conflict notice's "Load new version" button: replaces the segment the user is on with the version the server
 * holds now, keeping it open. It first lets any save of the segment finish, then reads the segment
 * again rather than applying the event it received: a save made just before the click may commit
 * after that event, and only the server knows which write is the last.
 *
 * @returns {Promise<boolean>} whether the segment was replaced
 */
export const loadLatestVersion = async (sid) => {
  if (loading.has(sid)) return false
  loading.add(sid)
  try {
    const held = pending.get(sid)
    if (!(await waitForSaves(findParts(sid)))) {
      throw new Error('A save of the segment is still pending')
    }
    const seq = getApplySeq()
    const typed = findParts(sid).map((part) => part.translation)
    const {segment, asOf} = await fetchSegment(sid)
    const parts = findParts(sid)
    if (!segment || parts.length === 0) throw new Error('Segment not found')
    // A newer state reached the store while reading, and closed the notice: nothing left to load
    if (changedSince(sid, seq)) return false
    // The user typed again after clicking: keep the new text, and the notice that still offers the
    // server version
    if (parts.some((part, i) => part.translation !== typed[i])) return false
    if (applyItems([{sid, segment, parts}]).length === 0) {
      // Split or merged in the other tab
      replaceRows(sid, segment, parts)
    }
    recordAsOf(sid, asOf)
    // What was just read is at least as new as the state held back when the user clicked
    if (held) recordAsOf(sid, held.asOf)
    // A newer state may have come in while loading, and the read may predate it: keep it held, with
    // its notice, so it is still applied when the user leaves the segment
    if (pending.get(sid) === held) {
      pending.delete(sid)
      removeNotification({uid: conflictUid(sid)})
    }
    refreshStatisticsSoon()
    return true
  } catch (error) {
    console.error('Could not load the new version of a segment', error)
    CatToolActions.addNotification({
      uid: conflictUid(sid),
      title: "Couldn't load the new version",
      text: 'Refresh the page as soon as you can to see the latest version of this segment. If you save it before then, you will overwrite that version.',
      type: 'error',
      autoDismiss: false,
    })
    return false
  } finally {
    finishRead(sid)
  }
}

/** The text of the whole segment as this tab last saved or loaded it. */
const lastSavedText = (parts) =>
  parts
    .map((part) => part.savedTranslation ?? '')
    .join(splittedTranslationPlaceholder)

// One reconnect read at a time: two overlapping reads would take the same snapshot of applySeq, and
// the older one, applied first, would make the newer one look stale
let resyncRunning = null
let resyncQueued = false

/**
 * After a reconnect: writes made while the socket was down are not replayed, so read again the
 * segments around the one the user is on. A segment the user is working on is left as it is, and
 * gets the conflict notice when the server text is no longer the one this tab last saved; the read
 * is held back, by the as_of of get-segments, for when the user leaves it. A server too old to send
 * that as_of holds nothing back: a later save of the user's could not be told from the read.
 */
export const resyncLoadedSegments = () => {
  if (resyncRunning) {
    resyncQueued = true
    return resyncRunning
  }
  resyncRunning = readLoadedSegments().finally(() => {
    resyncRunning = null
    if (resyncQueued) {
      resyncQueued = false
      return resyncLoadedSegments()
    }
  })
  return resyncRunning
}

const readLoadedSegments = () => {
  const around =
    SegmentStore.getCurrentSegmentId() ?? SegmentStore.getFirstSegmentId()
  if (!around) return Promise.resolve()
  const seq = getApplySeq()
  const heldAtStart = new Map(pending)
  return getSegments({
    jid: config.id_job,
    password: config.password,
    step: RESYNC_STEP,
    segment: wholeSegmentId(around),
    where: 'center',
  })
    .then(({data} = {}) => {
      const asOf = data?.as_of
      const items = []
      Object.values(data?.files ?? {}).forEach(({segments}) => {
        ;(segments ?? []).map(fromServer).forEach((segment) => {
          const sid = wholeSegmentId(segment.sid)
          const parts = findParts(sid)
          // A live update newer than this read already reached the store
          if (parts.length === 0 || changedSince(sid, seq)) return
          if (parts.some(isBusy)) {
            // A save still on its way would make the server text differ for no conflict
            const saving = parts.some((part) => isSegmentSavePending(part.sid))
            if (
              !saving &&
              (segment.translation ?? '') !== lastSavedText(parts) &&
              (!asOf || holdBack(sid, segment, asOf, 'offline'))
            ) {
              notifyConflict('offline', sid)
            }
            return
          }
          items.push({sid, segment, parts})
        })
      })
      const applied = applyItems(items)
      markChanged(applied, {by: 'offline'})
      // Fresher than anything held back while the socket was down, and on screen now
      applied.forEach(({sid}) => {
        recordAsOf(sid, asOf)
        // A state held back while reading may be newer than the read: keep it, with its notice
        if (pending.get(sid) !== heldAtStart.get(sid)) return
        pending.delete(sid)
        removeNotification({uid: conflictUid(sid)})
      })
      items
        .filter((item) => !applied.includes(item))
        .forEach(({sid}) => reloadSplitSegment(sid, undefined, 'offline'))
      if (applied.length > 0) refreshStatisticsSoon()
      // Issues changed while the socket was down are not replayed either
      if (config.isReview) {
        const current = SegmentStore.getCurrentSegmentId()
        if (current)
          SegmentActions.getSegmentVersionsIssues(wholeSegmentId(current))
        reloadQualityReportSoon()
      }
    })
    .catch((error) =>
      console.error(
        'Could not read the segments again after a reconnect',
        error,
      ),
    )
}

const issueAddedNote = (issue) => {
  const category = (config.lqa_flat_categories ?? []).find(
    ({id}) => String(id) === String(issue?.id_category),
  )
  const details = [category?.label, issue?.severity].filter(Boolean)
  return details.length > 0
    ? `Issue added: ${details.join(', ')}`
    : 'Issue added'
}

const markIssueChange = (event) => {
  if (event.action !== 'add' && event.action !== 'delete') return
  const sid = wholeSegmentId(event.id_segment)
  if (!canMark(findParts(sid))) return
  markRemoteUpdate(sid, {
    ...changedBy(event.actor),
    action: event.action,
    notes: [
      event.action === 'add' ? issueAddedNote(event.issue) : 'Issue deleted',
    ],
  })
}

const issuesTimers = new Map()
export const handleSegmentIssuesUpdated = (event) => {
  if (!isForOpenChunk(event)) return
  // The tab that changed the issue refreshed its panel from the response already
  if (hasOwnOrigin(event.origin)) return
  // Issues are shown on revise pages only: a translate page has nothing to update or tell
  if (!config.isReview) return
  // An issue always has an author: no actor here means a write this tab cannot attribute
  if (event.actor) {
    notifyCoEditing(event)
    markIssueChange(event)
  }
  const sid = wholeSegmentId(event.id_segment)
  // A status change that removed five issues sends five messages: refresh once
  clearTimeout(issuesTimers.get(sid))
  issuesTimers.set(
    sid,
    setTimeout(() => {
      issuesTimers.delete(sid)
      if (findParts(sid).length > 0)
        SegmentActions.getSegmentVersionsIssues(sid)
    }, ISSUES_REFRESH_MS),
  )
  reloadQualityReportSoon()
}

const COMMENT_TYPE = {comment: 1, resolve: 2}
const QUOTE_LENGTH = 60

/** The first line of a comment, without its mention placeholders, cut to fit the tooltip. */
const quoteComment = (message) => {
  const line = String(message ?? '')
    .replace(/{@([0-9]+|team)@}/g, '')
    .split('\n')
    .map((text) => text.replace(/\s+/g, ' ').trim())
    .find(Boolean)
  if (!line) return ''
  return line.length > QUOTE_LENGTH
    ? line.slice(0, QUOTE_LENGTH - 1).trimEnd() + '…'
    : line
}

/** Who wrote a comment, as the remote update indicator tells it. */
const commentBy = (data, sameUser) => {
  if (sameUser) return {by: 'self'}
  return data.full_name && !Number(data.is_anonymous)
    ? {by: 'user', name: data.full_name}
    : {by: 'other'}
}

/**
 * A comment socket message: marks the segment when a comment is added or a thread resolved on it
 * in another tab. The message names the tab that wrote it by its origin: this tab's own comments
 * are skipped, and the user's own comments from another tab are marked as such. A server that
 * sends no origin leaves the uid alone to tell them apart, and the user's own are skipped.
 */
export const handleCommentFromSocket = (data) => {
  if (!data || hasOwnOrigin(data.origin)) return
  // A deletion carries the type as a string, and is not marked
  if (data.message_type === '2') return
  const type = Number(data.message_type)
  if (type !== COMMENT_TYPE.comment && type !== COMMENT_TYPE.resolve) return
  const sameUser =
    data.uid == null ? ownUid === null : Number(data.uid) === ownUid
  if (sameUser && typeof data.origin !== 'string') return
  const sid = wholeSegmentId(data.id_segment)
  if (!canMark(findParts(sid))) return
  let note = 'Thread resolved'
  if (type === COMMENT_TYPE.comment) {
    const quote = quoteComment(data.message)
    note = quote ? `Comment added: “${quote}”` : 'Comment added'
  }
  markRemoteUpdate(sid, {
    // Two anonymous visitors share no uid to tell them apart
    ...commentBy(data, sameUser && data.uid != null),
    action: 'comment',
    notes: [note],
  })
}

/**
 * A bulk status change this tab sent has been written: the bulk bar stops waiting once all of its
 * requests have completed. The request_id names the request, so two bulks in flight are each
 * settled by their own completions. Other tabs follow the change through segments_updated.
 */
export const handleBulkActionCompleted = (event) => {
  if (!isForOpenChunk(event)) return
  if (event.action !== 'bulk_status_change') return
  if (hasOwnOrigin(event.origin)) recordOwnBulkCompletionOf(event.request_id)
}

// Leaving a segment, or the save that follows, is when a held-back state can be applied
let dispatchToken = null
export const startSegmentSync = () => {
  if (dispatchToken) return
  dispatchToken = AppDispatcher.register((action) => {
    if (
      action.actionType === SegmentConstants.CLOSE_SEGMENT ||
      action.actionType === SegmentConstants.OPEN_SEGMENT ||
      action.actionType === SegmentConstants.SET_SEGMENT_STATUS
    ) {
      if (pending.size > 0) setTimeout(flushPending)
    }
  })
}

/** Test helper: forget everything this module holds. */
export const resetSegmentSync = () => {
  pending.clear()
  coEditingNoticeShown = false
  ownUid = null
  clearTimeout(footerTimer)
  footerTimer = null
  issuesTimers.forEach((timer) => clearTimeout(timer))
  issuesTimers.clear()
  clearApplied()
  clearTimeout(qualityReportTimer)
  qualityReportTimer = null
  loading.clear()
  resyncRunning = null
  resyncQueued = false
  reloadAgain.clear()
  resetRemoteUpdates()
}
