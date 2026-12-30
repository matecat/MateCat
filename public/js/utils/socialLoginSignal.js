/**
 * Tells the tab that opened a social login window when the login has finished.
 *
 * Polling `newWindow.closed` is not enough: a provider page can cut the link between the two
 * windows, and then the window looks closed while the user is still logging in.
 *
 * The other half is in `_oauth_response_handler.html`, which writes FINISHED_KEY before it closes.
 */
const FINISHED_KEY = 'social_login_finished'
const PENDING_KEY = 'social_login_pending'

/**
 * How long a tab waits. A login window closed halfway leaves the mark behind, and an old mark must
 * not reload the tab when a login finishes in another one.
 */
const PENDING_TTL_MS = 30 * 60 * 1000

/**
 * Marks this tab as waiting. The mark is per tab and survives a reload.
 */
export const startSocialLogin = () => {
  try {
    window.sessionStorage.setItem(PENDING_KEY, String(Date.now()))
  } catch {
    // Storage is full or blocked: the page still reloads when the window closes.
  }
}

let isReloading = false

/**
 * Reloads the page, once. A closed window and the signal can both ask for it, and a second reload
 * would lose the message that the server only sends with the first.
 */
export const reloadOnce = () => {
  if (isReloading) return
  isReloading = true
  window.location.reload()
}

/**
 * Calls back when the login this tab started has finished. Other tabs are left alone.
 *
 * @param {Function} callback
 * @returns {Function} removes the listener
 */
export const onSocialLoginFinished = (callback) => {
  const listener = ({key}) => {
    if (key !== FINISHED_KEY) return

    const startedAt = Number(window.sessionStorage.getItem(PENDING_KEY))
    window.sessionStorage.removeItem(PENDING_KEY)

    if (Date.now() - startedAt < PENDING_TTL_MS) callback()
  }
  window.addEventListener('storage', listener)

  return () => window.removeEventListener('storage', listener)
}
