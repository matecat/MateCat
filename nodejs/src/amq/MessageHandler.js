/**
 * Created by PhpStorm.
 * @author: Domenico <ostico@gmail.com>, <domenico@translated.net>
 * Date: 11/11/2024
 */
import {logger} from '../utils.js';

const AI_ASSISTANT_EXPLAIN_MEANING = 'ai_assistant_explain_meaning';
const COMMENTS_TYPE = 'comment';
const GLOSSARY_TYPE_G = 'glossary_get';
const GLOSSARY_TYPE_S = 'glossary_set';
const GLOSSARY_TYPE_D = 'glossary_delete';
const GLOSSARY_TYPE_U = 'glossary_update';
const GLOSSARY_TYPE_DO = 'glossary_domains';
const GLOSSARY_TYPE_SE = 'glossary_search';
const GLOSSARY_TYPE_CH = 'glossary_check';
const GLOSSARY_TYPE_K = 'glossary_keys';
const CONTRIBUTIONS_TYPE = 'contribution';
const CONCORDANCE_TYPE = 'concordance';
const CROSS_LANG_CONTRIBUTIONS = 'cross_language_matches';
const BULK_STATUS_CHANGE_TYPE = 'bulk_segment_status_change';
const SEGMENT_DISABLED_TYPE = 'segment_disabled';
const SEGMENT_ENABLED_TYPE = 'segment_enabled';
const BULK_ACTION_COMPLETED_TYPE = 'bulk_action_completed';
const SEGMENTS_UPDATED_TYPE = 'segments_updated';
const SEGMENT_ISSUES_UPDATED_TYPE = 'segment_issues_updated';
const JOB_ROOM_REVOKED_TYPE = 'job_room_revoked';

const LOGOUT = 'logout';
const UPGRADE = 'upgrade';
const RELOAD = 'force_reload';
const ENGINE_QUOTA_EXCEEDED = 'quota_exceeded';
export const MESSAGE_NAME = 'message';
export const GLOBAL_MESSAGES = 'global_messages';

/*
 * Room names. A job, project or hashed job room is joined only from the claims of the socket token,
 * which PHP signs after checking a job password (LoginController::socketToken()). PHP names the
 * hashed job room itself (SocketRooms::job()): an HMAC of the job id, which node never computes. The
 * prefixes keep a job id from colliding with a user id, which shared the bare-number room space before.
 */
export const jobRoom = (idJob) => 'job:' + idJob;
export const projectRoom = (idProject) => 'project:' + idProject;

/*
 * Legacy, unverified rooms: joined from the bare ids the browser sends, while
 * allow_unverified_rooms is on. Their own prefix keeps a client-supplied id from naming a user's
 * room (a bare number) or a verified room, and only a positive integer is accepted at all.
 */
const POSITIVE_INTEGER = /^[1-9]\d*$/;
export const legacyJobRoom = (idJob) => POSITIVE_INTEGER.test(String(idJob)) ? 'legacy-job:' + idJob : null;
export const legacyProjectRoom = (idProject) => POSITIVE_INTEGER.test(String(idProject)) ? 'legacy-project:' + idProject : null;
export const JOB_ROOM_HASH_PATTERN = /^[0-9A-F]{64}$/;

/**
 * True while the server still joins sockets to the bare job and project ids the browser sends,
 * unverified. Legacy events then go to both the verified and the bare room, so a tab that has not
 * yet sent the job password keeps receiving them. Turned off in config once every tab sends it.
 */
/**
 * The hashed job room PHP named in the message (SocketRooms::job()), or null, logged, when it names
 * anything else: these messages must never reach a room a client can join without a job password.
 */
const hashedJobRoom = (message) => {
  const room = message.data.room;
  if (typeof room !== 'string' || !JOB_ROOM_HASH_PATTERN.test(room)) {
    logger.error('Missing or invalid job room in AMQ message', {type: message._type, room});
    return null;
  }
  return room;
};

export const allowsUnverifiedRooms = (application) => application?.options?.allowUnverifiedRooms !== false;

export class MessageHandler {

  constructor(application) {
    this.application = application;
  }

  /**
   * The verified room, plus the bare id room while unverified joins are still allowed.
   */
  withLegacyRoom = (verifiedRoom, legacyRoom) => {
    return allowsUnverifiedRooms(this.application) && legacyRoom ? [verifiedRoom, legacyRoom] : [verifiedRoom];
  };

  /**
   * Records the revocation first, so a socket that reconnects at once is already checked against it,
   * then tells the room and disconnects it. A failed record still disconnects: the room is emptied, and
   * only a token minted before the rotation could join it again.
   */
  revokeRoom = (room, message) => {
    const revokedAt = Number(message.data.revoked_at);
    const recorded = Number.isFinite(revokedAt) && this.application.roomRevocations
        ? this.application.roomRevocations.record(room, revokedAt)
        : Promise.reject(new Error('No revocation time to record'));

    return recorded
        .catch((err) => logger.error(['Job room revocation not recorded', {room}, err]))
        .then(() => {
          this.application.sendRoomNotifications(room, MESSAGE_NAME, {data: message.data.payload});
          this.application.disconnectRoom(room);
        });
  };

  onReceive = (message) => {

    if (!message?.data?.payload) {
      logger.error('Malformed AMQ message: missing data.payload', {type: message?._type});
      return;
    }

    let room;
    message.data.payload._type = message._type;
    switch (message._type) {
      case RELOAD:
        logger.info('RELOAD: ' + RELOAD + ' message received...');
        notifyUpgrade(this.application, false);
        return;
      case LOGOUT:
        logger.info('Forced logout: ' + LOGOUT + ' message received for user ' + message.data.uid + '...');
        room = message.data.uid.toString();
        break;
      case ENGINE_QUOTA_EXCEEDED:
      case COMMENTS_TYPE:
      case BULK_ACTION_COMPLETED_TYPE:
        // Every tab on the job, not only the one that started the action.
        if (!message.data.id_job) {
          // The type only: a comment or segment payload carries user text, which must not reach the logs.
          logger.error('Missing id_job in AMQ message', {type: message._type});
          return;
        }
        room = this.withLegacyRoom(jobRoom(message.data.id_job), legacyJobRoom(message.data.id_job));
        break;
      case SEGMENT_DISABLED_TYPE:
      case SEGMENT_ENABLED_TYPE:
        if (!message.data.id_project) {
          logger.error('Missing id_project in AMQ message', {type: message._type});
          return;
        }
        room = this.withLegacyRoom(projectRoom(message.data.id_project), legacyProjectRoom(message.data.id_project));
        break;
      case SEGMENTS_UPDATED_TYPE:
      case SEGMENT_ISSUES_UPDATED_TYPE:
        // These carry translation text, so they go only to the hashed room of the job, which a tab
        // joins only by proving a job password: never to a legacy room, which any logged-in user can
        // join by sending a job id.
        room = hashedJobRoom(message);
        if (!room) {
          return;
        }
        break;
      case JOB_ROOM_REVOKED_TYPE:
        // A password of the job changed (see JobRoomRevokedMessage): tell the room, then empty it.
        room = hashedJobRoom(message);
        if (!room) {
          return;
        }
        logger.info(['Revoking the job room', {type: message._type, room}]);
        return this.revokeRoom(room, message);
      case GLOBAL_MESSAGES:
        this.application.sendBroadcastServiceMessage(
            MESSAGE_NAME,
            {data: message.data.payload}
        );

        return;
      default:
        if (!message.data.id_client) {
          // The type only: an unknown type may carry translation text, which must not reach the logs.
          logger.error('Missing id_client in AMQ message', {type: message._type});
          return;
        }
        room = message.data.id_client;
        break;
    }

    // The type and the room only: the payload carries translations, comments and user names.
    logger.debug(['Sending message to room', MESSAGE_NAME, room, {type: message._type}]);

    this.application.sendRoomNotifications(
      room,
      MESSAGE_NAME,
      {data: message.data.payload}
    );
  }
}

export const notifyUpgrade = (application, isRebooting = true) => {

  const disconnectMessage = {
    payload: {
      _type: isRebooting ? UPGRADE : RELOAD
    }
  };

  logger.info(['Disconnecting clients...', disconnectMessage]);

  application.sendBroadcastServiceMessage(
    MESSAGE_NAME,
    {
      _type: (isRebooting ? UPGRADE : RELOAD),
      data: disconnectMessage.payload
    }
  );

  if (isRebooting) {
    setTimeout(() => {
      logger.info('Exit...');
      application._socketIOServer.disconnectSockets(true);
      setTimeout(() => {
        process.exit(0);
      }, 500);
    }, 1000);
  }

}
