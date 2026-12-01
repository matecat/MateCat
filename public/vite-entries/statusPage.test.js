// The 4xx/5xx status pages load only this entry, so it alone keeps their
// theme current after the inline head script has set it.
const THEME_STORAGE_KEY = 'matecat-theme'

const loadEntry = () => {
  jest.isolateModules(() => {
    require('./statusPage')
  })
}

beforeEach(() => {
  window.localStorage.clear()
  delete document.documentElement.dataset.theme
  window.matchMedia = jest.fn(() => ({
    matches: false,
    addEventListener: jest.fn(),
    removeEventListener: jest.fn(),
  }))
})

test('a status page applies a stored dark theme', () => {
  window.localStorage.setItem(THEME_STORAGE_KEY, 'dark')
  loadEntry()
  expect(document.documentElement.dataset.theme).toBe('dark')
})

test('a status page follows a theme chosen in another tab', () => {
  loadEntry()
  expect(document.documentElement.dataset.theme).toBeUndefined()

  window.localStorage.setItem(THEME_STORAGE_KEY, 'dark')
  window.dispatchEvent(
    new StorageEvent('storage', {key: THEME_STORAGE_KEY, newValue: 'dark'}),
  )
  expect(document.documentElement.dataset.theme).toBe('dark')
})
