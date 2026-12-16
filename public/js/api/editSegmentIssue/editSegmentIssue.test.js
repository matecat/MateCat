import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {editSegmentIssue} from './editSegmentIssue'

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

const capture = () => {
  const seen = {}
  mswServer.use(
    http.post(url, async ({request}) => {
      seen.form = await request.formData()
      seen.clientId = request.headers.get('X-Client-Id')
      return HttpResponse.json({issue: {id: 5}})
    }),
  )
  return seen
}

test('names this tab in the X-Client-Id header, not in the body', async () => {
  config.id_client = 'tab-1'
  const seen = capture()

  await expect(
    editSegmentIssue({
      idSegment: '101',
      issueId: '5',
      issueDetails: {severity: 'Major'},
    }),
  ).resolves.toEqual({issue: {id: 5}})

  expect(seen.form.get('severity')).toBe('Major')
  expect(seen.form.get('client_id')).toBeNull()
  expect(seen.clientId).toBe('tab-1')
})

test('sends no X-Client-Id before the socket has named the tab', async () => {
  const seen = capture()

  await editSegmentIssue({idSegment: '101', issueId: '5', issueDetails: {}})

  expect(seen.clientId).toBeNull()
})
