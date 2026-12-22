import {http, HttpResponse} from 'msw'
import {mswServer} from '../../mocks/mswServer'
import {checkJobKeysHaveGlossary} from './checkJobKeysHaveGlossary'
import {getDomainsList} from './getDomainsList'
import {getGlossaryCheck} from './getGlossaryCheck'
import {getGlossaryForSegment} from './getGlossaryForSegment'
import {getGlossaryMatch} from './getGlossaryMatch'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
  id_job: 12,
  password: 'translatepw',
  currentPassword: 'reviewpw',
}

// the server reads the phase, and so the keys to use, from this password
test.each([
  ['_get', getGlossaryForSegment],
  ['_search', getGlossaryMatch],
  ['_check', getGlossaryCheck],
  ['_keys', checkJobKeysHaveGlossary],
  ['_domains', getDomainsList],
])('glossary/%s sends the password of the current page', async (path, send) => {
  let body
  mswServer.use(
    http.post(
      `${config.basepath}api/app/mymemory/glossary/${path}`,
      async ({request}) => {
        body = JSON.parse(await request.text())
        return HttpResponse.json({success: true})
      },
    ),
  )

  await send({})

  expect(body.password).toBe('reviewpw')
})
