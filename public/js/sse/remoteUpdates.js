import {useCallback, useSyncExternalStore} from 'react'

/**
 * The segments changed by someone else since the user last opened them: another user, the same user
 * in another tab, or a write read again after a reconnect. Kept in memory only, by whole segment id.
 *
 * Each mark is {change, earlier}: the last change, and how many changes came before it.
 * A change is {by, name, action, at, status, translationChanged, notes}:
 * - by: 'user' (name is set), 'self' (the user in another tab), 'other' (no name), 'offline'
 * - status: {from, to} when the status changed
 * - notes: lines about issues and comments
 */
const marks = new Map()
const listeners = new Set()

const notify = () => listeners.forEach((listener) => listener())

export const markRemoteUpdate = (sid, change) => {
  const key = String(sid)
  const previous = marks.get(key)
  marks.set(key, {
    change: {
      notes: [],
      translationChanged: false,
      ...change,
      at: Date.now(),
    },
    earlier: previous ? previous.earlier + 1 : 0,
  })
  notify()
}

export const clearRemoteUpdate = (sid) => {
  if (marks.delete(String(sid))) notify()
}

export const getRemoteUpdate = (sid) => marks.get(String(sid))

export const subscribeRemoteUpdates = (listener) => {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export const resetRemoteUpdates = () => {
  if (marks.size === 0) return
  marks.clear()
  notify()
}

/** The mark of segment `sid`, or undefined; the component re-renders when it changes. */
export const useRemoteUpdate = (sid) => {
  const getSnapshot = useCallback(() => getRemoteUpdate(sid), [sid])
  return useSyncExternalStore(subscribeRemoteUpdates, getSnapshot)
}
