import {getMatecatApiDomain} from '../../utils/getMatecatApiDomain'
import {flattenObject} from '../../utils/queryString'
import {REVISE_STEP_NUMBER, SEGMENTS_STATUS} from '../../constants/Constants'

/**
 * Mark approved filtered segments
 *
 * @param {Array} segments
 * @param {Object} [options]
 * @param {string} [options.idJob=config.id_job]
 * @param {string} [options.password=config.currentPassword]
 * @param {number} [options.revisionNumber=config.revisionNumber] only picks the requested status:
 *        the server checks it against the phase the password resolves to and never sends it back.
 * @param {string} [options.requestId] sent back in the bulk_action_completed of this request
 * @returns {Promise<object>}
 */
export const approveSegments = async (
  segments,
  {
    idJob = config.id_job,
    password = config.currentPassword,
    revisionNumber = config.revisionNumber,
    requestId,
  } = {},
) => {
  const dataParams = flattenObject({
    segments_id: segments,
    status:
      revisionNumber === REVISE_STEP_NUMBER.REVISE1
        ? SEGMENTS_STATUS.APPROVED
        : SEGMENTS_STATUS.APPROVED2,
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
