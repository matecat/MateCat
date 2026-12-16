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
  expect(result).toEqual({ok: true, token: 'tok', jobRoom: false})
})

test('sends neither header when called without a job', async () => {
  const captured = captureHeaders()

  await getSocketAuthToken()

  expect(captured).toEqual({jobId: null, jobPassword: null})
})

// A JWT as LoginController::socketToken() signs it: the claims sit under the issuer
const jwt = (claims) => {
  const encode = (value) =>
    btoa(JSON.stringify(value))
      .replace(/\+/g, '-')
      .replace(/\//g, '_')
      .replace(/=+$/, '')
  return [
    encode({typ: 'JWT', alg: 'HS256'}),
    encode({iss: 'matecat', matecat: claims}),
    'signature',
  ].join('.')
}

const answerWith = (token) =>
  mswServer.use(
    http.get(
      '*/api/app/user/login/socket',
      () => new HttpResponse(null, {headers: {'xsrf-token': token}}),
    ),
  )

test('tells whether the token grants the job room', async () => {
  // The name encodes to both base64url-only characters, - and _
  answerWith(
    jwt({uid: 1, id_job: 77, room: 'A'.repeat(64), name: '??>>??>>~~'}),
  )

  const result = await getSocketAuthToken({jobId: 77, jobPassword: 'pwd'})

  expect(result.jobRoom).toBe(true)
})

test('tells a token without the job room, given for a password that no longer opens the job', async () => {
  answerWith(jwt({uid: 1}))

  const result = await getSocketAuthToken({jobId: 77, jobPassword: 'old'})

  expect(result.jobRoom).toBe(false)
})
