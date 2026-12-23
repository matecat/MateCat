/**
 * Whether the token names a job room: the server leaves it out, and still answers 200, when the job
 * password no longer opens the job (rotated, split, merged). Only read to tell the user: node checks
 * the signature.
 */
const grantsJobRoom = (token) => {
  try {
    const payload = token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/')
    const claims = JSON.parse(atob(payload))
    return typeof claims[claims.iss]?.room === 'string'
  } catch {
    return false
  }
}

/**
 * The socket token. On an editor page it also names the job room, when the job id and the page
 * password prove access: the headers keep the password out of the access logs.
 *
 * @param {Object} [options]
 * @param {string|number} [options.jobId]
 * @param {string} [options.jobPassword] the password that opened the page (translate or review)
 * @returns {Promise<{ok: boolean, token: string, jobRoom: boolean}>} jobRoom: whether the token
 *   grants the job room
 */
export const getSocketAuthToken = async ({jobId, jobPassword} = {}) => {
  const tokenResponse = await fetch('/api/app/user/login/socket', {
    ...(jobId &&
      jobPassword && {
        headers: {
          'X-Job-Id': String(jobId),
          'X-Job-Password': jobPassword,
        },
      }),
  })
  if (tokenResponse.ok) {
    const token = tokenResponse.headers.get('xsrf-token')
    return Promise.resolve({ok: true, token, jobRoom: grantsJobRoom(token)})
  } else {
    return Promise.reject(tokenResponse)
  }
}
