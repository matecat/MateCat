import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {replaceAllIntoSegments} from './replaceAllIntoSegments'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
  id_job: '77',
  currentPassword: 'jobpwd',
  revisionNumber: undefined,
}

const url = config.basepath + 'api/app/replace-all'

test('posts replace-all with job credentials from config and returns data', async () => {
  let form
  mswServer.use(
    http.post(url, async ({request}) => {
      form = await request.formData()
      return HttpResponse.json({total: 3})
    }),
  )

  const response = await replaceAllIntoSegments({
    token: 'tok',
    source: 'hello',
    target: 'ciao',
    status: 'all',
    matchcase: false,
    exactmatch: false,
    replace: 'world',
    revisionNumber: 2,
  })

  expect(response).toEqual({total: 3})
  expect(form.get('id_job')).toBe('77')
  expect(form.get('password')).toBe('jobpwd')
  expect(form.get('source')).toBe('hello')
  expect(form.get('target')).toBe('ciao')
  expect(form.get('replace')).toBe('world')
  expect(form.get('status')).toBe('all')
  // replace-all is always scoped to the current chunk
  expect(form.get('inCurrentChunkOnly')).toBe('true')
  // the phase is resolved from the password, so no revision number is sent
  expect(form.get('revision_number')).toBeNull()
})

test('prefers explicit idJob and password over config defaults', async () => {
  let form
  mswServer.use(
    http.post(url, async ({request}) => {
      form = await request.formData()
      return HttpResponse.json({total: 0})
    }),
  )

  await replaceAllIntoSegments({idJob: '999', password: 'other', replace: 'x'})

  expect(form.get('id_job')).toBe('999')
  expect(form.get('password')).toBe('other')
})

test('sends the client id of this tab only when one is set', async () => {
  const forms = []
  mswServer.use(
    http.post(url, async ({request}) => {
      forms.push({
        form: await request.formData(),
        clientId: request.headers.get('X-Client-Id'),
      })
      return HttpResponse.json({total: 0})
    }),
  )

  config.id_client = 'client-abc'
  await replaceAllIntoSegments({replace: 'x'})
  delete config.id_client
  await replaceAllIntoSegments({replace: 'x'})

  expect(forms[0].clientId).toBe('client-abc')
  expect(forms[0].form.get('client_id')).toBeNull()
  expect(forms[1].clientId).toBeNull()
})

test('rejects with the response on a non-ok status', async () => {
  mswServer.use(http.post(url, () => new HttpResponse(null, {status: 500})))

  const result = await replaceAllIntoSegments({replace: 'x'}).catch(
    (error) => error,
  )

  expect(result.ok).toBe(false)
})

test('rejects with the errors array when the payload carries errors', async () => {
  const errors = [{code: 1, message: 'nope'}]
  mswServer.use(http.post(url, () => HttpResponse.json({errors})))

  const result = await replaceAllIntoSegments({replace: 'x'}).catch(
    (error) => error,
  )

  expect(result).toEqual(errors)
})
