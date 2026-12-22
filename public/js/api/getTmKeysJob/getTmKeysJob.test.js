import {getTmKeysJob} from './getTmKeysJob'

jest.mock('../../utils/getMatecatApiDomain', () => ({
  getMatecatApiDomain: () => 'https://dev.matecat.com/',
}))

describe('getTmKeysJob', () => {
  const previousConfig = global.config

  beforeEach(() => {
    global.config = {
      id_job: 12,
      password: 'translatepw',
      currentPassword: 'reviewpw',
    }
    global.fetch = jest.fn(() =>
      Promise.resolve({ok: true, json: () => Promise.resolve({tm_keys: []})}),
    )
  })

  afterEach(() => {
    global.config = previousConfig
  })

  test('sends the password of the current page, so in revise the server answers for a revisor', async () => {
    await expect(getTmKeysJob()).resolves.toEqual({tm_keys: []})

    expect(global.fetch).toHaveBeenCalledWith(
      'https://dev.matecat.com/api/app/tm-keys/12/reviewpw',
      {credentials: 'include'},
    )
  })
})
