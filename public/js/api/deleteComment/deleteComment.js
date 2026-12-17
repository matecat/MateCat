import {getMatecatApiDomain} from '../../utils/getMatecatApiDomain'

/**
 * Delete user comment
 *
 * @param {Object} options
 * @param {string} options.idComment
 * @param {string} options.idSegment
 * @param {string} [options.idJob=config.id_job]
 * @param {string} [options.password=config.currentPassword]
 * @returns {Promise<object>}
 */
export const deleteComment = async ({
  idComment,
  idSegment,
  idJob = config.id_job,
  password = config.currentPassword,
}) => {
  // No source_page: the server only lets this password delete comments of the phase it resolves to.
  const dataParams = {
    id_comment: idComment,
    id_segment: idSegment,
    id_job: idJob,
    password,
  }
  const formData = new FormData()

  Object.keys(dataParams).forEach((key) => {
    if (dataParams[key] !== undefined) formData.append(key, dataParams[key])
  })
  const response = await fetch(
    `${getMatecatApiDomain()}api/app/comment/delete`,
    {
      method: 'POST',
      credentials: 'include',
      // Names this tab in the comment socket echo, as on every other write
      ...(config.id_client ? {headers: {'X-Client-Id': config.id_client}} : {}),
      body: formData,
    },
  )

  if (!response.ok) return Promise.reject(response)

  const {errors, ...data} = await response.json()
  if (errors && errors.length > 0) return Promise.reject(errors)

  return data
}
