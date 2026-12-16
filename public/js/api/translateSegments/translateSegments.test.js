import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {translateSegments} from './translateSegments'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
  id_job: '77',
  password: 'jobpwd',
  id_client: 'tab-1',
}

const capture = (password = 'jobpwd') => {
  const seen = {}
  mswServer.use(
    http.post(
      `${config.basepath}api/v2/jobs/77/${password}/segments/status`,
      async ({request}) => {
        seen.form = await request.formData()
        seen.clientId = request.headers.get('X-Client-Id')
        return HttpResponse.json({data: 'OK'})
      },
    ),
  )
  return seen
}

test('sends the request id and names this tab in the X-Client-Id header', async () => {
  const seen = capture()

  await expect(
    translateSegments(['1', '2'], {requestId: 'req-1'}),
  ).resolves.toEqual({data: 'OK'})

  expect(seen.form.get('status')).toBe('translated')
  expect(seen.form.get('request_id')).toBe('req-1')
  expect(seen.form.get('client_id')).toBeNull()
  expect(seen.clientId).toBe('tab-1')
})

test('sends no request id when none is given, to the password given', async () => {
  const seen = capture('otherpwd')

  await translateSegments(['1'], {password: 'otherpwd'})

  expect(seen.form.get('request_id')).toBeNull()
})
