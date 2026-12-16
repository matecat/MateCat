import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {sendSegmentVersionIssueComment} from './sendSegmentVersionIssueComment'

const url =
  'http://localhost/api/v2/jobs/77/jobpwd/segments/101/translation-issues/5/comments'

beforeEach(() => {
  global.config = {
    basepath: 'http://localhost/',
    enableMultiDomainApi: false,
    id_job: '77',
    currentPassword: 'jobpwd',
  }
})

const captureForm = () => {
  const seen = {}
  mswServer.use(
    http.post(url, async ({request}) => {
      seen.form = await request.formData()
      seen.clientId = request.headers.get('X-Client-Id')
      return HttpResponse.json({errors: [], comment: {id: 1}})
    }),
  )
  return seen
}

test('names this tab with its client id, so it can tell the echo of the comment apart', async () => {
  config.id_client = 'tab-1'
  const seen = captureForm()

  await sendSegmentVersionIssueComment('101', '5', {message: 'Fixed'})

  expect(seen.form.get('message')).toBe('Fixed')
  expect(seen.clientId).toBe('tab-1')
  expect(seen.form.get('client_id')).toBeNull()
})

test('sends no client id when the tab has none', async () => {
  const seen = captureForm()

  await sendSegmentVersionIssueComment('101', '5', {message: 'Fixed'})

  expect(seen.clientId).toBeNull()
})
