import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {getTmKeysJob} from './getTmKeysJob'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
  id_job: 12,
  password: 'translatepw',
  currentPassword: 'reviewpw',
}

test('sends the password of the current page, so in revise the server answers for a revisor', async () => {
  // only the review password is handled: any other request fails the test
  mswServer.use(
    http.get(config.basepath + 'api/app/tm-keys/12/reviewpw', () =>
      HttpResponse.json({tm_keys: [{key: 'k1'}]}),
    ),
  )

  await expect(getTmKeysJob()).resolves.toEqual({tm_keys: [{key: 'k1'}]})
})
