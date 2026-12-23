import {http, HttpResponse} from 'msw'
import {mswServer} from '../../../mocks/mswServer'
import {getOutsourceQuote} from './getOutsourceQuote'

global.config = {
  basepath: 'http://localhost/',
  enableMultiDomainApi: false,
}

const url = config.basepath + 'api/app/outsource-to'

test('asks the quote saying that this panel opens the order page', async () => {
  let received
  mswServer.use(
    http.post(url, async ({request}) => {
      received = await request.formData()
      return HttpResponse.json({errors: [], data: [], return_url: {}})
    }),
  )

  const response = await getOutsourceQuote(
    '10',
    'ppass',
    '20',
    'jpass',
    '',
    'premium',
    '1',
    'EUR',
  )

  expect(response).toEqual({data: [], return_url: {}})
  // the server gives the keys of the quotes only to a panel that opens the order page
  expect(received.get('orderPage')).toBe('1')
  expect(received.get('pid')).toBe('10')
  expect(received.get('typeOfService')).toBe('premium')
})
