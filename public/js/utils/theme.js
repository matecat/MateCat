// Colour theme preference, kept in this browser only (localStorage).
//
// The preference is 'light', 'dark' or 'system'; with nothing stored the app
// follows the device setting ('system'). The resolved theme is written as data-theme on <html>, which
// the :root[data-theme='dark'] palette in tokens/_colors.scss keys off.
//
// The same resolution also runs inline in every page <head>, from the PHPTAL
// macro lib/View/templates/theme-boot.html, so the theme is set before the
// first paint; this module keeps it current afterwards. theme.test.js runs
// that script against resolveTheme, so the two cannot drift apart.

export const THEME_STORAGE_KEY = 'matecat-theme'
const DARK_QUERY = '(prefers-color-scheme: dark)'
const THEME_PREFERENCES = ['light', 'dark', 'system']
const DEFAULT_THEME_PREFERENCE = 'system'

// A choice that could not be stored (storage blocked): kept for this page so
// it is not read back as 'system' and overridden by the device setting.
let unsavedPreference = null

export const getThemePreference = () => {
  if (unsavedPreference) return unsavedPreference
  try {
    const stored = window.localStorage.getItem(THEME_STORAGE_KEY)
    return THEME_PREFERENCES.includes(stored)
      ? stored
      : DEFAULT_THEME_PREFERENCE
  } catch {
    return DEFAULT_THEME_PREFERENCE
  }
}

const systemPrefersDark = () =>
  typeof window.matchMedia === 'function' &&
  window.matchMedia(DARK_QUERY).matches

export const resolveTheme = (preference) => {
  if (preference === 'dark') return 'dark'
  if (preference === 'system') return systemPrefersDark() ? 'dark' : 'light'
  return 'light'
}

export const applyTheme = (preference = getThemePreference()) => {
  const root = document.documentElement
  if (resolveTheme(preference) === 'dark') {
    root.dataset.theme = 'dark'
  } else {
    delete root.dataset.theme
  }
}

const prefersReducedMotion = () =>
  typeof window.matchMedia === 'function' &&
  window.matchMedia('(prefers-reduced-motion: reduce)').matches

// Cross-fade between the two themes with the View Transitions API: the
// browser snapshots the page once, so the cost does not grow with the DOM
// (the cattool can hold thousands of segments). Browsers without the API, and
// users who ask for reduced motion, switch instantly.
const applyThemeAnimated = (preference) => {
  const changes =
    document.documentElement.dataset.theme !==
    (resolveTheme(preference) === 'dark' ? 'dark' : undefined)
  if (
    changes &&
    typeof document.startViewTransition === 'function' &&
    !prefersReducedMotion()
  ) {
    document.startViewTransition(() => applyTheme(preference))
  } else {
    applyTheme(preference)
  }
}

export const setThemePreference = (preference) => {
  if (!THEME_PREFERENCES.includes(preference)) return
  try {
    if (preference === DEFAULT_THEME_PREFERENCE) {
      window.localStorage.removeItem(THEME_STORAGE_KEY)
    } else {
      window.localStorage.setItem(THEME_STORAGE_KEY, preference)
    }
    unsavedPreference = null
  } catch {
    // Storage blocked: the choice still applies to this page.
    unsavedPreference = preference
  }
  applyThemeAnimated(preference)
}

// Whether a storage event changes the stored theme (a null key is a clear).
// A newer stored choice, or its removal, replaces the one kept unsaved.
export const followStorageChange = (event) => {
  if (event.key !== THEME_STORAGE_KEY && event.key !== null) return false
  unsavedPreference = null
  return true
}

let started = false

// Follow OS changes while the preference is 'system', and pick up a choice
// made in another tab. Safe to call more than once.
export const initTheme = () => {
  applyTheme()
  if (started) return
  started = true

  if (typeof window.matchMedia === 'function') {
    const query = window.matchMedia(DARK_QUERY)
    const onSystemChange = () => {
      if (getThemePreference() === 'system') applyTheme('system')
    }
    if (typeof query.addEventListener === 'function') {
      query.addEventListener('change', onSystemChange)
    } else if (typeof query.addListener === 'function') {
      query.addListener(onSystemChange)
    }
  }

  window.addEventListener('storage', (event) => {
    if (followStorageChange(event)) applyTheme()
  })
}
