import {readFileSync, readdirSync} from 'fs'
import {resolve} from 'path'
import {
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
    setThemePreference('dark')
    expect(window.localStorage.getItem(THEME_STORAGE_KEY)).toBe('dark')
    expect(currentTheme()).toBe('dark')
  })

  test('still switches the page when storage is blocked', () => {
    const setItem = jest
      .spyOn(Storage.prototype, 'setItem')
      .mockImplementation(() => {
        throw new Error('SecurityError')
      })
    setThemePreference('dark')
    setItem.mockRestore()
    expect(currentTheme()).toBe('dark')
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
  const storageListeners = []
  beforeEach(() => {
    jest.isolateModules(() => {
      freshInitTheme = require('./theme').initTheme
    })
    const addEventListener = window.addEventListener.bind(window)
    jest.spyOn(window, 'addEventListener').mockImplementation((type, fn) => {
      if (type === 'storage') storageListeners.push(fn)
      addEventListener(type, fn)
    })
  })
  afterEach(() => {
    window.addEventListener.mockRestore()
    storageListeners
      .splice(0)
      .forEach((fn) => window.removeEventListener('storage', fn))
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
  const bootScript = readFileSync(
    resolve(__dirname, '../../../lib/View/templates/theme-boot.html'),
    'utf8',
  ).match(/<script metal:define-macro="THEME_BOOT"[^>]*>([^]*?)<\/script>/)[1]

  const runBootScript = () => {
    delete document.documentElement.dataset.theme
    // eslint-disable-next-line no-new-func
    new Function(bootScript)()
    return currentTheme()
  }

  // PHPTAL escapes '&' in a <script> body and rejects a bare '<': either would
  // break the script in the rendered page.
  test('survives PHPTAL rendering of the page template', () => {
    expect(bootScript).not.toMatch(/[&<]/)
  })

  // Redirect handlers paint nothing, so they do not need it.
  test('runs in every page template', () => {
    const dir = resolve(__dirname, '../../../lib/View/templates')
    const missing = readdirSync(dir)
      .filter((name) => /^_.*\.html$/.test(name))
      .filter(
        (name) =>
          ![
            '_oauth_response_handler.html',
            '_redirectSuccessPage.html',
          ].includes(name),
      )
      .filter(
        (name) =>
          !readFileSync(resolve(dir, name), 'utf8').includes(
            'metal:use-macro="templates/theme-boot.html/THEME_BOOT"',
          ),
      )
    expect(missing).toEqual([])
  })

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
