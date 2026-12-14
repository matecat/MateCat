/**
 * What real-time segment sync remembers for the life of the page. Kept apart from segmentSync.js,
 * which imports the save queue, so that the save queue can record its own as_of without a circular
 * import.
 */

// The newest as_of applied to each whole segment id: an event at or before it is stale
const lastAsOf = new Map()
// sha256 of every id_client this tab has had. The id changes on each reconnect, and a save still in
// flight carries the old one: forgetting it would make that save's echo look like another user's.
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

const toHex = (buffer) =>
  Array.from(new Uint8Array(buffer))
    .map((byte) => byte.toString(16).padStart(2, '0'))
    .join('')

/**
 * Adds the sha256 of a new id_client to the tab's own origins. The server sends the hash, never the
 * raw id, because the raw id is the name of the tab's private room.
 */
export const registerClientId = async (clientId) => {
  if (!clientId || !globalThis.crypto?.subtle) return
  const digest = await globalThis.crypto.subtle.digest(
    'SHA-256',
    new TextEncoder().encode(String(clientId)),
  )
  ownOrigins.add(toHex(digest))
}

/** Test helper: forget everything. */
export const resetSegmentSyncState = () => {
  lastAsOf.clear()
  ownOrigins.clear()
}
