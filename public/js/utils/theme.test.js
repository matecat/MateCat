import {
  THEME_BOOT_SCRIPT,
  THEME_CHANGE_EVENT,
  THEME_STORAGE_KEY,
  applyTheme,
  getThemePreference,
  resolveTheme,
  setThemePreference,
} from './theme'

const listeners = new Set()
let systemDark = false

const setSystemDark = (value) => {
  systemDark = value
  listeners.forEach((listener) => listener({matches: value}))
}

beforeEach(() => {
  window.localStorage.clear()
  delete document.documentElement.dataset.theme
  listeners.clear()
  systemDark = false
  window.matchMedia = jest.fn(() => ({
    get matches() {
      return systemDark
    },
    addEventListener: (_type, listener) => listeners.add(listener),
    removeEventListener: (_type, listener) => listeners.delete(listener),
  }))
})

const currentTheme = () => document.documentElement.dataset.theme ?? 'light'

describe('theme preference', () => {
  test('stays light when nothing is stored', () => {
    applyTheme()
    expect(getThemePreference()).toBe('light')
    expect(currentTheme()).toBe('light')
  })

  test('applies a stored dark preference', () => {
    window.localStorage.setItem(THEME_STORAGE_KEY, 'dark')
    applyTheme()
    expect(currentTheme()).toBe('dark')
  })

  test('ignores an unknown stored value', () => {
    window.localStorage.setItem(THEME_STORAGE_KEY, 'sepia')
    applyTheme()
    expect(getThemePreference()).toBe('light')
    expect(currentTheme()).toBe('light')
  })

  test('system follows the operating system setting', () => {
    setSystemDark(true)
    expect(resolveTheme('system')).toBe('dark')
    setSystemDark(false)
    expect(resolveTheme('system')).toBe('light')
  })

  test('choosing dark stores it and switches the page', () => {
    const onChange = jest.fn()
    window.addEventListener(THEME_CHANGE_EVENT, onChange)
    setThemePreference('dark')
    window.removeEventListener(THEME_CHANGE_EVENT, onChange)

    expect(window.localStorage.getItem(THEME_STORAGE_KEY)).toBe('dark')
    expect(currentTheme()).toBe('dark')
    expect(onChange.mock.calls[0][0].detail).toEqual({preference: 'dark'})
  })

  test('choosing light clears the stored value', () => {
    setThemePreference('dark')
    setThemePreference('light')
    expect(window.localStorage.getItem(THEME_STORAGE_KEY)).toBeNull()
    expect(currentTheme()).toBe('light')
  })
})

describe('initTheme', () => {
  // A fresh module per test: initTheme registers its listeners only once.
  let freshInitTheme
  beforeEach(() => {
    jest.isolateModules(() => {
      freshInitTheme = require('./theme').initTheme
    })
  })

  test('tracks the operating system while the preference is system', () => {
    window.localStorage.setItem(THEME_STORAGE_KEY, 'system')
    freshInitTheme()
    expect(currentTheme()).toBe('light')

    setSystemDark(true)
    expect(currentTheme()).toBe('dark')

    setSystemDark(false)
    expect(currentTheme()).toBe('light')
  })

  test('picks up a choice made in another tab', () => {
    freshInitTheme()
    window.localStorage.setItem(THEME_STORAGE_KEY, 'dark')
    window.dispatchEvent(
      new StorageEvent('storage', {key: THEME_STORAGE_KEY, newValue: 'dark'}),
    )
    expect(currentTheme()).toBe('dark')
  })
})

describe('head boot script', () => {
  const runBootScript = () => {
    delete document.documentElement.dataset.theme
    // eslint-disable-next-line no-new-func
    new Function(THEME_BOOT_SCRIPT)()
    return currentTheme()
  }

  test.each([
    [null, false],
    [null, true],
    ['light', true],
    ['dark', false],
    ['system', false],
    ['system', true],
    ['sepia', true],
  ])(
    'matches resolveTheme for stored %p with system dark %p',
    (stored, dark) => {
      if (stored) window.localStorage.setItem(THEME_STORAGE_KEY, stored)
      setSystemDark(dark)
      expect(runBootScript()).toBe(resolveTheme(getThemePreference()))
    },
  )
})
