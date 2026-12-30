import {
  onSocialLoginFinished,
  reloadOnce,
  startSocialLogin,
} from './socialLoginSignal'

const finish = (key = 'social_login_finished') =>
  window.dispatchEvent(new StorageEvent('storage', {key}))

describe('socialLoginSignal', () => {
  let callback
  let stop

  beforeEach(() => {
    window.sessionStorage.clear()
    callback = jest.fn()
    stop = onSocialLoginFinished(callback)
  })

  afterEach(() => stop())

  it('calls back once when the login this tab started finishes', () => {
    startSocialLogin()
    expect(callback).not.toHaveBeenCalled()

    finish()
    finish()

    expect(callback).toHaveBeenCalledTimes(1)
  })

  it('leaves alone a tab that did not start a login', () => {
    finish()

    expect(callback).not.toHaveBeenCalled()
  })

  it.each([
    ['still waits after a slow login', 29, 1],
    ['forgets a login abandoned long ago', 30, 0],
  ])('%s', (_, minutes, calls) => {
    const now = jest.spyOn(Date, 'now').mockReturnValue(1_800_000_000_000)
    startSocialLogin()
    now.mockReturnValue(1_800_000_000_000 + minutes * 60 * 1000)

    finish()

    expect(callback).toHaveBeenCalledTimes(calls)
    now.mockRestore()
  })

  it('ignores other storage changes and keeps waiting', () => {
    startSocialLogin()
    finish('wanted_url')
    expect(callback).not.toHaveBeenCalled()

    finish()
    expect(callback).toHaveBeenCalledTimes(1)
  })

  it('does not throw when the browser refuses to store the mark', () => {
    const setItem = jest
      .spyOn(Storage.prototype, 'setItem')
      .mockImplementation(() => {
        throw new DOMException('full', 'QuotaExceededError')
      })

    expect(() => startSocialLogin()).not.toThrow()
    expect(setItem).toHaveBeenCalledTimes(1)
    setItem.mockRestore()
  })

  it('reloads the page only once', () => {
    // jsdom cannot reload: it reports each attempt through console.error.
    const consoleError = jest
      .spyOn(console, 'error')
      .mockImplementation(() => {})

    reloadOnce()
    reloadOnce()

    expect(consoleError).toHaveBeenCalledTimes(1)
    expect(consoleError).toHaveBeenCalledWith(
      expect.objectContaining({
        type: 'not implemented',
        message: expect.stringContaining('navigation'),
      }),
    )
    consoleError.mockRestore()
  })

  it('stops listening when asked to', () => {
    startSocialLogin()
    stop()
    finish()

    expect(callback).not.toHaveBeenCalled()
  })
})
