import SHA256 from 'crypto-js/sha256'

/**
 * What real-time segment sync remembers for the life of the page. Kept apart from segmentSync.js,
 * which imports the save queue, so that the save queue can record its own as_of without a circular
 * import.
 */

// The newest as_of applied to each whole segment id: an event at or before it is stale
const lastAsOf = new Map()
// sha256 of every id_client this tab has had. The id is stable across reconnects; a new one comes only
// if the socket listener mounts again, and a save still in flight then carries the old one: forgetting
// it would make that save's echo look like another user's.
const ownOrigins = new Set()

const wholeSegmentId = (sid) => String(sid).split('-')[0]

export const getLastAsOf = (sid) => lastAsOf.get(wholeSegmentId(sid))

/** Remembers `asOf` for the segment, unless a newer one is already known. */
export const recordAsOf = (sid, asOf) => {
  if (!asOf) return
  const id = wholeSegmentId(sid)
  const last = lastAsOf.get(id)
  if (!last || asOf > last) lastAsOf.set(id, asOf)
}

export const hasOwnOrigin = (origin) =>
  typeof origin === 'string' && ownOrigins.has(origin)

/**
 * Adds the sha256 of a new id_client to the tab's own origins. The server sends the hash, never the
 * raw id, because the raw id is the name of the tab's private room. crypto-js rather than SubtleCrypto,
 * which browsers withhold from pages served over plain http.
 */
export const registerClientId = (clientId) => {
  if (!clientId) return
  ownOrigins.add(SHA256(String(clientId)).toString())
}

// Counts every write of a segment into the store, so that a read can tell whether the segment changed
// while it was on its way
let applySeq = 0
const appliedAt = new Map()

export const getApplySeq = () => applySeq

export const markApplied = (sid) => appliedAt.set(sid, ++applySeq)

/** Whether `sid` was written into the store after the moment `seq` was taken. */
export const changedSince = (sid, seq) => (appliedAt.get(sid) ?? 0) > seq

export const clearApplied = () => appliedAt.clear()

// The apply sequence when the latest bulk status change this tab sent for each whole segment started
const bulkStartedAt = new Map()

/** Remembers that a bulk status change of these segments is about to be sent. */
export const markBulkStarted = (sids) => {
  sids.forEach((sid) => bulkStartedAt.set(wholeSegmentId(sid), applySeq))
}

/**
 * Whether live sync wrote `sid` into the store after this tab's latest bulk status change of it was
 * sent: that state is newer than the one the bulk reports. With several bulks of the same segment in
 * flight the latest start is used, so a row is never kept back from a bulk sent after its live update.
 */
export const changedSinceBulkStarted = (sid) => {
  const id = wholeSegmentId(sid)
  return bulkStartedAt.has(id) && changedSince(id, bulkStartedAt.get(id))
}

// Whether the socket is up and has named this tab, so that its own bulk completions can reach it
let socketReady = false
// Bulk status changes this tab sent and still waits for, oldest first
const bulkWaiters = []
const BULK_WAIT_MS = 30000

const settle = (waiter, completed) => {
  clearTimeout(waiter.timer)
  bulkWaiters.splice(bulkWaiters.indexOf(waiter), 1)
  waiter.resolve(completed)
}

export const setSocketReady = (ready) => {
  socketReady = ready
  // Completions sent while the socket is down are lost: stop waiting for them
  if (!ready) [...bulkWaiters].forEach((waiter) => settle(waiter, false))
}

/**
 * Waits for the bulk_action_completed messages of `count` bulk status change requests this tab is
 * about to send, one per request. Call it before sending them: a small bulk can complete before its
 * response arrives.
 *
 * @returns {Promise<boolean>} true once all have arrived; false if the socket is down, goes down, or
 *   they have not arrived in time
 */
export const expectOwnBulkCompletions = (count, timeoutMs = BULK_WAIT_MS) => {
  let waiter
  const promise = new Promise((resolve) => {
    if (!socketReady || count <= 0) {
      resolve(false)
      return
    }
    waiter = {remaining: count, resolve}
    waiter.timer = setTimeout(() => settle(waiter, false), timeoutMs)
    bulkWaiters.push(waiter)
  })
  // Lets the sender settle its own bulk, not the oldest one
  promise.waiter = waiter
  return promise
}

/**
 * Stops waiting for a bulk status change: its requests failed, so nothing will complete. Without a
 * waiter, it is the oldest one.
 */
export const cancelOwnBulkWait = (waiter = bulkWaiters[0]) => {
  if (waiter && bulkWaiters.includes(waiter)) settle(waiter, false)
}

/**
 * Counts one completion of a bulk status change this tab sent: one arrived over the socket, or a
 * request enqueued no work and so will never send one.
 */
export const recordOwnBulkCompletion = (waiter = bulkWaiters[0]) => {
  if (!waiter || !bulkWaiters.includes(waiter)) return
  waiter.remaining -= 1
  if (waiter.remaining === 0) settle(waiter, true)
}

/** Test helper: forget everything. */
export const resetSegmentSyncState = () => {
  lastAsOf.clear()
  ownOrigins.clear()
  bulkStartedAt.clear()
  ;[...bulkWaiters].forEach((waiter) => settle(waiter, false))
  socketReady = false
}
