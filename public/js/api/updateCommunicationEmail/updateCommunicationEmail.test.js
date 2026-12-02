import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {
  DEFAULT_ERROR_MESSAGE,
  updateCommunicationEmail,
} from './updateCommunicationEmail'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
}

const url = `${config.basepath}api/v2/user/communication-email`

describe('updateCommunicationEmail', () => {
  test('sends a PUT with the address as communication_email', async () => {
    let captured
    mswServer.use(
      http.put(url, async ({request}) => {
        captured = {
          method: request.method,
          contentType: request.headers.get('Content-Type'),
          body: await request.json(),
        }
        return HttpResponse.json({
          uid: 1,
          email: 'login@example.com',
          communication_email: 'news@example.com',
        })
      }),
    )

    const data = await updateCommunicationEmail('news@example.com')

    expect(captured).toEqual({
      method: 'PUT',
      contentType: 'application/json',
      body: {communication_email: 'news@example.com'},
    })
    expect(data).toEqual({
      uid: 1,
      email: 'login@example.com',
      communication_email: 'news@example.com',
    })
  })

  test('sends null to clear the address', async () => {
    let body
    mswServer.use(
      http.put(url, async ({request}) => {
        body = await request.json()
        return HttpResponse.json({uid: 1, communication_email: null})
      }),
    )

    const data = await updateCommunicationEmail(null)

    expect(body).toEqual({communication_email: null})
    expect(data.communication_email).toBeNull()
  })

  test('rejects with the server error message on a 400', async () => {
    mswServer.use(
      http.put(url, () =>
        HttpResponse.json(
          {error: 'Invalid communication email'},
          {status: 400},
        ),
      ),
    )

    await expect(updateCommunicationEmail('nope')).rejects.toThrow(
      'Invalid communication email',
    )
  })

  test('rejects with a default message when the error body is not JSON', async () => {
    mswServer.use(http.put(url, () => new HttpResponse('oops', {status: 500})))

    await expect(updateCommunicationEmail('a@b.co')).rejects.toThrow(
      DEFAULT_ERROR_MESSAGE,
    )
  })

  test('rejects when a success body is not JSON, instead of reporting a cleared address', async () => {
    mswServer.use(http.put(url, () => new HttpResponse('oops', {status: 200})))

    await expect(updateCommunicationEmail('a@b.co')).rejects.toThrow()
  })
})
