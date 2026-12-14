/**
 * The socket token. On an editor page it also names the job room, when the job id and the page
 * password prove access: the headers keep the password out of the access logs.
 *
 * @param {Object} [options]
 * @param {string|number} [options.jobId]
 * @param {string} [options.jobPassword] the password that opened the page (translate or review)
 * @returns {Promise<object>}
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
    return Promise.resolve({
      ok: true,
      token: tokenResponse.headers.get('xsrf-token'),
    })
  } else {
    return Promise.reject(tokenResponse)
  }
}
