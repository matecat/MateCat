import {getMatecatApiDomain} from '../../utils/getMatecatApiDomain'

/**
 * Send a comment for a specific issue
 *
 * @param {string} idSegment
 * @param {string} idIssue
 * @param {Object} paramsToSend
 * @param {string} [idJob=config.id_job]
 * @param {string} [password=config.currentPassword]
 * @returns {Promise<object>}
 */
export const sendSegmentVersionIssueComment = async (
  idSegment,
  idIssue,
  paramsToSend,
  idJob = config.id_job,
  password = config.currentPassword,
) => {
  const dataParams = {
    ...paramsToSend,
    // Names this tab in the segment_issues_updated echo
    ...(config.id_client && {client_id: config.id_client}),
  }
  const formData = new FormData()

  Object.keys(dataParams).forEach((key) => {
    formData.append(key, dataParams[key])
  })
  const response = await fetch(
    `${getMatecatApiDomain()}api/v2/jobs/${idJob}/${password}/segments/${idSegment}/translation-issues/${idIssue}/comments`,
    {
      method: 'POST',
      credentials: 'include',
      body: formData,
    },
  )

  if (!response.ok) {
    if (response.headers.get('Content-Length') !== '0') {
      const data = await response.json()
      return Promise.reject({errors: data.errors ?? data})
    } else {
      return Promise.reject()
    }
  }

  const {errors, ...data} = await response.json()
  if (errors && errors.length > 0) return Promise.reject({errors})

  return data
}
