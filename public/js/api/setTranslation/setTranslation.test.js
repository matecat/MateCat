import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {setTranslation} from './setTranslation'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
}

const url = config.basepath + 'api/app/set-translation'

const answer = (resolver) => mswServer.use(http.post(url, resolver))

// Answers every save and returns the fields it was sent
const receiveRequest = () => {
  const received = {}
  answer(async ({request}) => {
    Object.assign(received, Object.fromEntries(await request.formData()))
    return HttpResponse.json({data: 'OK'})
  })
  return received
}

// The save queue tells a lost connection from a server failure by the response on the rejection:
// every answer the server gives must carry it.
describe('setTranslation', () => {
  test('resolves with the data of a successful save', async () => {
    answer(() => HttpResponse.json({data: 'OK', propagation: null}))

    await expect(setTranslation({id_segment: 1})).resolves.toEqual({
      data: 'OK',
      propagation: null,
    })
  })

  test('rejects a refusal with the server errors and the response', async () => {
    const errors = [{code: -5, message: 'disabled'}]
    answer(() => HttpResponse.json({errors}))

    const rejection = await setTranslation({id_segment: 1}).catch((e) => e)

    expect(rejection.errors).toEqual(errors)
    expect(rejection.response.status).toBe(200)
  })

  test('rejects an error page that is not JSON with the response', async () => {
    answer(() => new HttpResponse('<html>Bad gateway</html>', {status: 502}))

    const rejection = await setTranslation({id_segment: 1}).catch((e) => e)

    expect(rejection.response.status).toBe(502)
  })

  test('rejects a successful status with an unreadable body with the response', async () => {
    answer(() => new HttpResponse('not json', {status: 200}))

    const rejection = await setTranslation({id_segment: 1}).catch((e) => e)

    expect(rejection.response.status).toBe(200)
  })

  test('rejects a lost connection without a response', async () => {
    answer(() => HttpResponse.error())

    const rejection = await setTranslation({id_segment: 1}).catch((e) => e)

    expect(rejection.response).toBeUndefined()
    expect(rejection.errors).toBeUndefined()
  })

  test('names this tab in the X-Client-Id header', async () => {
    let clientId
    answer(({request}) => {
      clientId = request.headers.get('X-Client-Id')
      return HttpResponse.json({data: 'OK'})
    })

    config.id_client = 'tab-1'
    await setTranslation({id_segment: 1})
    delete config.id_client

    expect(clientId).toBe('tab-1')
  })

  test('sends no X-Client-Id before the socket has named the tab', async () => {
    let clientId
    answer(({request}) => {
      clientId = request.headers.get('X-Client-Id')
      return HttpResponse.json({data: 'OK'})
    })

    await setTranslation({id_segment: 1})

    expect(clientId).toBeNull()
  })

  test('sends typed tag-like text unencoded and the real tags as they are, as the backend expects for now', async () => {
    const received = receiveRequest()

    await setTranslation({
      id_segment: '5',
      translation: 'A &lt;g&gt; b <g id="1">c</g> &lt;b&gt;',
    })

    expect(received.id_segment).toBe('5')
    expect(received.translation).toBe('A <g> b <g id="1">c</g> &lt;b&gt;')
  })

  test('leaves out the fields that have no value', async () => {
    const received = receiveRequest()

    await setTranslation({id_segment: '5', translation: 'a', propagate: null})

    expect(received).not.toHaveProperty('propagate')
  })

  test('rejects a failed request with the response and its errors', async () => {
    answer(() =>
      HttpResponse.json(
        {errors: [{code: -10, message: 'error'}]},
        {status: 500},
      ),
    )

    await expect(
      setTranslation({id_segment: '5', translation: 'a'}),
    ).rejects.toMatchObject({
      response: {status: 500},
      errors: [{code: -10, message: 'error'}],
    })
  })
})
