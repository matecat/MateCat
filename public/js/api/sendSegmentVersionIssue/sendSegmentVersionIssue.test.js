import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {sendSegmentVersionIssue} from './sendSegmentVersionIssue'

const url =
  'http://localhost/api/v2/jobs/77/jobpwd/segments/101/translation-issues'

beforeEach(() => {
  global.config = {
    basepath: 'http://localhost/',
    enableMultiDomainApi: false,
    id_job: '77',
    currentPassword: 'jobpwd',
  }
})

const capture = () => {
  const seen = {}
  mswServer.use(
    http.post(url, async ({request}) => {
      seen.form = await request.formData()
      seen.clientId = request.headers.get('X-Client-Id')
      return HttpResponse.json({issue: {id: 1}})
    }),
  )
  return seen
}

test('names this tab in the X-Client-Id header, not in the body', async () => {
  config.id_client = 'tab-1'
  const seen = capture()

  await expect(
    sendSegmentVersionIssue({
      idSegment: '101',
      issueDetails: {id_category: 3, severity: 'Minor'},
    }),
  ).resolves.toEqual({issue: {id: 1}})

  expect(seen.form.get('severity')).toBe('Minor')
  expect(seen.form.get('client_id')).toBeNull()
  expect(seen.clientId).toBe('tab-1')
})

test('sends no X-Client-Id before the socket has named the tab', async () => {
  const seen = capture()

  await sendSegmentVersionIssue({idSegment: '101', issueDetails: {}})

  expect(seen.clientId).toBeNull()
})
