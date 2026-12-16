import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {deleteSegmentIssue} from './deleteSegmentIssue'

const url =
  'http://localhost/api/v2/jobs/77/jobpwd/segments/101/translation-issues/5'

beforeEach(() => {
  global.config = {
    basepath: 'http://localhost/',
    enableMultiDomainApi: false,
    id_job: '77',
    currentPassword: 'jobpwd',
  }
})

const captureRequest = () => {
  const seen = {}
  mswServer.use(
    http.delete(url, ({request}) => {
      seen.clientId = request.headers.get('X-Client-Id')
      seen.query = new URL(request.url).search
      return new HttpResponse(null, {status: 200})
    }),
  )
  return seen
}

test('names this tab with its client id, so it can tell the echo of the deletion apart', async () => {
  config.id_client = 'tab-1'
  const seen = captureRequest()

  await deleteSegmentIssue({idSegment: '101', idIssue: '5'})

  expect(seen.clientId).toBe('tab-1')
  // Never in the query string, which the access logs record
  expect(seen.query).toBe('')
})

test('sends no client id when the tab has none', async () => {
  const seen = captureRequest()

  await deleteSegmentIssue({idSegment: '101', idIssue: '5'})

  expect(seen.clientId).toBeNull()
})
