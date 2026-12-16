import {getMatecatApiDomain} from '../../utils/getMatecatApiDomain'
import {flattenObject} from '../../utils/queryString'

/**
 * Mark as translated filtered segments
 *
 * @param {Array} segments
 * @param {Object} [options]
 * @param {string} [options.idJob=config.id_job]
 * @param {string} [options.password=config.password]
 * @param {string} [options.requestId] sent back in the bulk_action_completed of this request
 * @returns {Promise<object>}
 */
export const translateSegments = async (
  segments,
  {idJob = config.id_job, password = config.password, requestId} = {},
) => {
  const dataParams = flattenObject({
    segments_id: segments,
    status: 'translated',
    ...(requestId && {request_id: requestId}),
  })
  const formData = new FormData()

  Object.keys(dataParams).forEach((key) => {
    formData.append(key, dataParams[key])
  })
  const response = await fetch(
    `${getMatecatApiDomain()}api/v2/jobs/${idJob}/${password}/segments/status`,
    {
      method: 'POST',
      credentials: 'include',
      // Names this tab in the socket echo of the change
      ...(config.id_client && {headers: {'X-Client-Id': config.id_client}}),
      body: formData,
    },
  )

  if (!response.ok) {
    if (response.headers.get('Content-Length') !== '0') {
      const data = await response.json()
      return Promise.reject({response, errors: data.errors ?? data})
    } else {
      return Promise.reject({response})
    }
  }

  const {errors, ...data} = await response.json()
  if (errors && errors.length > 0) return Promise.reject({response, errors})

  return data
}
