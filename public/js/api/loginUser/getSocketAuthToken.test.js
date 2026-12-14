import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {getSocketAuthToken} from './getSocketAuthToken'

const captureHeaders = () => {
  const captured = {}
  mswServer.use(
    http.get('*/api/app/user/login/socket', ({request}) => {
      captured.jobId = request.headers.get('X-Job-Id')
      captured.jobPassword = request.headers.get('X-Job-Password')
      return new HttpResponse(null, {headers: {'xsrf-token': 'tok'}})
    }),
  )
  return captured
}

test('names the job room by sending the job id and the page password as headers', async () => {
  const captured = captureHeaders()

  const result = await getSocketAuthToken({jobId: 77, jobPassword: 'pwd'})

  expect(captured).toEqual({jobId: '77', jobPassword: 'pwd'})
  expect(result).toEqual({ok: true, token: 'tok'})
})

test('sends neither header when called without a job', async () => {
  const captured = captureHeaders()

  await getSocketAuthToken()

  expect(captured).toEqual({jobId: null, jobPassword: null})
})
