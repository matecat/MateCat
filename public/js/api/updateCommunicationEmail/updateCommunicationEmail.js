import {getMatecatApiDomain} from '../../utils/getMatecatApiDomain'

export const DEFAULT_ERROR_MESSAGE = 'Unable to save the communication email'

/**
 * Set or clear the logged user's communication email.
 *
 * @param {string|null} communicationEmail null or an empty string clears it
 * @returns {Promise<{uid: number, email: string, communication_email: string|null}>}
 *          rejects with an Error carrying the server message
 */
export const updateCommunicationEmail = async (communicationEmail) => {
  const response = await fetch(
    `${getMatecatApiDomain()}api/v2/user/communication-email`,
    {
      method: 'PUT',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({communication_email: communicationEmail}),
    },
  )

  if (!response.ok) {
    const data = await response.json().catch(() => ({}))
    return Promise.reject(new Error(data?.error || DEFAULT_ERROR_MESSAGE))
  }

  return response.json()
}
