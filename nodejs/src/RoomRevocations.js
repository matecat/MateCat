/**
 * When each job room was last revoked, shared by every worker through Redis.
 *
 * A socket token names the job room for 60 seconds after PHP mints it. Disconnecting the room on a
 * password rotation does not stop a token minted just before it, with the rotated password, from
 * joining again: the handshake asks this store, and drops the job rooms of a token issued before the
 * last revocation. Kept for twice the token's lifetime, after which no such token is still valid.
 */
export const REVOCATION_TTL_MS = 120000;

const key = (room) => 'socket_job_room_revoked_at:' + room;

export class RoomRevocations {

  constructor(redis) {
    this.redis = redis;
  }

  /**
   * @param {string} room the hashed job room
   * @param {number} revokedAt milliseconds since the epoch, on PHP's clock, as the tokens' room_issued_at
   */
  record = (room, revokedAt) => this.redis.set(key(room), String(revokedAt), 'PX', REVOCATION_TTL_MS);

  /**
   * @return {Promise<number|null>} when the room was last revoked, or null if not in the last two minutes
   */
  revokedAt = async (room) => {
    const value = await this.redis.get(key(room));
    return value === null || value === undefined ? null : Number(value);
  };
}
