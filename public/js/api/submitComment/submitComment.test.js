import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {submitComment} from './submitComment'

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
    http.post('http://localhost/api/app/comment/create', async ({request}) => {
      seen.form = await request.formData()
      seen.clientId = request.headers.get('X-Client-Id')
      return HttpResponse.json({data: {}})
    }),
  )
  return seen
}

test('names this tab in the X-Client-Id header, so it can tell the echo of the comment apart', async () => {
  config.id_client = 'tab-1'
  const seen = capture()

  await submitComment({idSegment: 101, username: 'Mario', message: 'Hi'})

  expect(seen.clientId).toBe('tab-1')
  expect(seen.form.get('id_client')).toBeNull()
})

test('sends no client id before the socket has named the tab', async () => {
  const seen = capture()

  await submitComment({idSegment: 101, username: 'Mario', message: 'Hi'})

  expect(seen.clientId).toBeNull()
  expect(seen.form.get('id_client')).toBeNull()
})
