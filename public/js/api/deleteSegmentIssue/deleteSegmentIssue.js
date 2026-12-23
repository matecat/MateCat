import {getMatecatApiDomain} from '../../utils/getMatecatApiDomain'

/**
 * Delete segment issue
 *
 * @param {Object} options
 * @param {string} options.idSegment
 * @param {string} options.idIssue
 * @param {string} [options.idJob=config.id_job]
 * @param {string} [options.password=config.currentPassword]
 * @returns {Promise<object>}
 */
export const deleteSegmentIssue = async ({
  idSegment,
  idIssue,
  idJob = config.id_job,
  password = config.currentPassword,
}) => {
  // No revision_number: the phase is derived server side from this password.
  const response = await fetch(
    `${getMatecatApiDomain()}api/v2/jobs/${idJob}/${password}/segments/${idSegment}/translation-issues/${idIssue}`,
    {
      method: 'DELETE',
      credentials: 'include',
      // A header, not the query string: the id is the name of this tab's private socket room, and
      // the access logs record the query string
      ...(config.id_client && {headers: {'X-Client-Id': config.id_client}}),
      // The issue panel sends pending deletions while the page is being left
      keepalive: true,
    },
  )
  if (!response.ok) {
    if (response.headers.get('Content-Length') !== '0') {
      const data = await response.json()
      return Promise.reject({errors: data.errors ?? data})
    } else {
      return Promise.reject()
    }
  } else {
    return true
  }
}
