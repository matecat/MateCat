/**
 * Created by PhpStorm.
 * @author: Domenico <ostico@gmail.com>, <domenico@translated.net>
 * Date: 11/11/2024
 */
import {Server} from 'socket.io';
import {setupWorker} from '@socket.io/sticky';
import {createAdapter} from '@socket.io/redis-adapter';
import jwt from 'jsonwebtoken';
import {Redis} from 'ioredis';
import {Reader} from './amq/AMQconnector.js';
import {MessageHandler, MESSAGE_NAME, GLOBAL_MESSAGES, JOB_ROOM_HASH_PATTERN, jobRoom, projectRoom, legacyJobRoom, legacyProjectRoom, allowsUnverifiedRooms} from './amq/MessageHandler.js';
import {logger, getWebSocketClientAddress} from './utils.js';
import {RoomRevocations} from './RoomRevocations.js';

/**
 * The rooms the socket token entitles the socket to, from the claims PHP signed after checking the
 * job password. An absent or malformed claim gives no room.
 */
export const verifiedRoomsFromClaims = (claims) => {
  const rooms = [];
  if (Number.isInteger(claims?.id_job) && claims.id_job > 0) {
    rooms.push(jobRoom(claims.id_job));
  }
  if (Number.isInteger(claims?.id_project) && claims.id_project > 0) {
    rooms.push(projectRoom(claims.id_project));
  }
  if (typeof claims?.room === 'string' && JOB_ROOM_HASH_PATTERN.test(claims.room)) {
    rooms.push(claims.room);
  }
  return rooms;
};

/**
 * The tab's id becomes the name of its private room, and the client chooses it. So it must not be
 * able to name a room the socket was not granted: a bare number is a user's room, a 64-character
 * uppercase hex string is a job room, and job: / project: rooms carry a colon. Letters, digits and
 * dashes only, which covers a UUID and the aligner's fallback id.
 */
export const isValidClientId = (uuid) =>
    typeof uuid === 'string'
    && /^[A-Za-z0-9-]{1,128}$/.test(uuid)
    && !/^\d+$/.test(uuid)
    && !JOB_ROOM_HASH_PATTERN.test(uuid);

/**
 * A handshake id the client sends: a string, or a number for the ids the page reads from its
 * config. Anything else, an object above all, would throw once coerced to a string.
 */
const isHandshakeId = (value) => typeof value === 'string' || typeof value === 'number';

/** The legacy room ids are optional, and any falsy value means absent: no room is joined. */
const isOptionalHandshakeId = (value) => !value || isHandshakeId(value);

/**
 * The handshake fields arrive as parsed JSON, so any of them can be an object. Each one is checked
 * before it is used, because a throw in a Socket.IO middleware is an unhandled rejection, and that
 * ends the worker with every socket on it. The token is left to jwt.verify(), which refuses a
 * non-string one.
 */
const isWellFormedHandshake = (auth) =>
    isHandshakeId(auth['x-userid'])
    && isOptionalHandshakeId(auth['x-jobid'])
    && isOptionalHandshakeId(auth['x-projectid']);

export const createAuthMiddleware = (authSecretKey, log, allowUnverifiedRooms = true, revocations = null) => {
  return (socket, next) => {
    try {
      authenticate(socket, next, authSecretKey, log, allowUnverifiedRooms, revocations);
    } catch (err) {
      // Refuse the handshake rather than let the throw end the worker. authenticate() calls next()
      // only as its last step, so it has not been called yet.
      log.error(['Authentication error unexpected failure', err]);
      next(new Error('Authentication error'));
    }
  };
};

const authenticate = (socket, next, authSecretKey, log, allowUnverifiedRooms, revocations) => {
  let auth = null;

  if (
      socket.handshake.headers &&
      socket.handshake.headers['x-token'] &&
      socket.handshake.headers['x-userid'] &&
      socket.handshake.headers['x-uuid']
  ) {
    auth = socket.handshake.headers;
  } else if (
      socket.handshake.auth &&
      socket.handshake.auth['x-token'] &&
      socket.handshake.auth['x-userid'] &&
      socket.handshake.auth['x-uuid']
  ) {
    auth = socket.handshake.auth;
  } else {
    return next(new Error('Authentication not provided'));
  }

  if (!isWellFormedHandshake(auth)) {
    log.error(['Authentication error malformed handshake']);
    return next(new Error('Authentication error malformed handshake'));
  }

  if (!isValidClientId(auth['x-uuid'])) {
    log.error(['Authentication error invalid uuid']);
    return next(new Error('Authentication error invalid uuid'));
  }

  let decoded;
  try {
    // The synchronous form, so that any throw below stays inside the caller's try.
    decoded = jwt.verify(auth['x-token'], authSecretKey, {algorithms: ['HS256']});
  } catch (err) {
    log.error(['Authentication error invalid JWT', err]);
    return next(new Error('Authentication error invalid JWT'));
  }
  if (!Object.prototype.hasOwnProperty.call(decoded, decoded.iss)) {
    log.error(['Authentication error invalid iss claim', decoded.iss]);
    return next(new Error('Authentication error invalid iss claim'));
  }
  if (parseInt(auth['x-userid']) !== decoded[decoded.iss].uid) {
    log.error([
      'Authentication error invalid user id',
      auth['x-userid'],
      decoded[decoded.iss].uid,
    ]);
    return next(new Error('Authentication error invalid user id'));
  }
  // The uid from the signed claim, never the header: parseInt() accepts '42abc', which would
  // then be joined as a room name.
  socket.user_id = String(decoded[decoded.iss].uid);
  socket.uuid = auth['x-uuid'];
  socket.verifiedRooms = verifiedRoomsFromClaims(decoded[decoded.iss]);
  // Legacy, unverified: the ids the browser sends, in their own namespace. Kept only during
  // the rollout.
  if (allowUnverifiedRooms && auth['x-jobid']) {
    socket.jobId = legacyJobRoom(auth['x-jobid']) ?? undefined;
  }
  if (allowUnverifiedRooms && auth['x-projectid']) {
    socket.projectId = legacyProjectRoom(auth['x-projectid']) ?? undefined;
  }

  const claims = decoded[decoded.iss];
  if (!revocations || typeof claims.room !== 'string' || !socket.verifiedRooms.includes(claims.room)) {
    return next();
  }
  dropRoomsOfARevokedToken(socket, next, claims, revocations, log);
};

/**
 * The job rooms of a token minted before the job room was last revoked were granted by a password
 * that may since have been rotated: the socket keeps its user and tab rooms, and loses those. Fails
 * closed: when the revocation cannot be read, the job rooms are dropped too.
 */
const dropRoomsOfARevokedToken = (socket, next, claims, revocations, log) => {
  revocations.revokedAt(claims.room)
      .then((revokedAt) => {
        if (revokedAt !== null && !(Number(claims.room_issued_at) > revokedAt)) {
          log.info(['Socket joined without its job rooms: the token predates the last revocation']);
          socket.verifiedRooms = [];
        }
      })
      .catch((err) => {
        log.error(['Socket joined without its job rooms: the revocation could not be read', err]);
        socket.verifiedRooms = [];
      })
      .finally(() => next());
};

export class Application {

  constructor(server, amqParameters, options, deps = {}) {
    const RedisClient = deps.Redis || Redis;
    const SocketIOServer = deps.Server || Server;
    const socketSetupWorker = deps.setupWorker || setupWorker;
    const ReaderClass = deps.Reader || Reader;
    const MessageHandlerClass = deps.MessageHandler || MessageHandler;
    const redisCreateAdapter = deps.createAdapter || createAdapter;

    this.logger = deps.logger || logger;
    this.options = options;

    this.pubGlobalMessageClient = new RedisClient(this.options.redis);

    this.logger.info(['Connecting redis for adapter started', this.options.redis]);
    const pubClient = new RedisClient(this.options.redis);

    pubClient.on('error', (err) => {
      this.logger.error(err);
    });

    const subClient = pubClient.duplicate();

    this._socketIOServer = new SocketIOServer(server, {
      path: this.options.path,
      pingTimeout: 5000,
      cors: {
        methods: ['GET', 'POST', 'OPTIONS'],
        origin: this.options.allowedOrigins,
        credentials: true,
      },
      adapter: redisCreateAdapter(pubClient, subClient),
    });

    // setup connection with the primary process
    socketSetupWorker(this._socketIOServer);
    this.logger.info(['Worker started', this.options.workerId]);

    this.roomRevocations = new RoomRevocations(this.pubGlobalMessageClient);
    this._socketIOServer.use(createAuthMiddleware(this.options.authSecretKey, this.logger, allowsUnverifiedRooms(this), this.roomRevocations));

    this._Reader = new ReaderClass(
        amqParameters.read_queue,
        amqParameters.connectOptions,
        (new MessageHandlerClass(this)).onReceive,
    );
  }

  start = () => {
    this._socketIOServer.on('connection', (socket) => {

      this.setClientIpAddressOnSocket(socket);

      socket.join([socket.user_id, socket.uuid, ...(socket.verifiedRooms ?? [])]);
      if (socket.jobId) {
        socket.join(socket.jobId);
      }
      if (socket.projectId) {
        socket.join(socket.projectId);
      }

      this.logger.debug('JOINED USER:', {
        'user_id': socket.user_id,
        'uuid': socket.uuid,
        'jobId': socket.jobId,
        'projectId': socket.projectId,
        'verifiedRooms': socket.verifiedRooms,
      });

      this.logger.debug({
        message: 'Client connected ' + socket.id,
        remote_ip: socket.clientAddress,
        user_id: socket.user_id,
        uuid: socket.uuid,
      });

      socket.on('disconnect', () => {
        this.logger.debug({
          message: 'Client disconnected ' + socket.id,
          remote_ip: socket.clientAddress,
          user_id: socket.user_id,
          uuid: socket.uuid,
        });
      });

      socket.emit(MESSAGE_NAME, {
        data: {
          _type: 'ack',
          clientId: socket.uuid,
          user_id: socket.user_id,
          serverVersion: this.options.serverVersion,
        },
      });

      this.dispatchGlobalMessages(socket.uuid);
    });

    return this;

  };

  /**
   * Extends the socket object with a property and a function to retrieve the client ip address
   * @param socket
   */
  setClientIpAddressOnSocket = (socket) => {
    socket.clientAddress = getWebSocketClientAddress(socket);
  };

  sendBroadcastServiceMessage = (type, message) => {
    this._socketIOServer.emit(type, message);
  };

  /**
   *
   * @param room
   * @param type
   * @param message
   */
  sendRoomNotifications = (room, type, message) => {
    this._socketIOServer.to(room).emit(type, message);
  };

  /**
   * Disconnects every socket in the room, on every worker (the Redis adapter relays it). The
   * underlying connection stays open, so a message emitted to the room just before still arrives
   * first; the client then reconnects, and its handshake decides again which rooms it joins.
   *
   * @param room
   */
  disconnectRoom = (room) => {
    this._socketIOServer.in(room).disconnectSockets(false);
  };

  /**
   * Dispatch global messages
   */
  dispatchGlobalMessages = (uuid) => {

    const GLOBAL_MESSAGES_LIST_KEY = 'global_message_list_ids';
    const GLOBAL_MESSAGES_ELEMENT_KEY = 'global_message_list_element_';

    this.pubGlobalMessageClient.smembers(
        GLOBAL_MESSAGES_LIST_KEY,
        (err, ids) => {

          if (err || !ids) {
            this.logger.error('Failed to fetch global message ids', err);
            return;
          }

          ids.forEach((id) => {

            this.pubGlobalMessageClient.get(
                GLOBAL_MESSAGES_ELEMENT_KEY + id,
                (err, element) => {

                  if (err) {
                    this.logger.error('Failed to fetch global message element', err);
                    return;
                  }

                  if (element !== null) {
                    let parsed;

                    try {
                      parsed = JSON.parse(element);
                    } catch (parseErr) {
                      this.logger.error('Failed to parse global message element', {id, error: parseErr.message});
                      return;
                    }

                    this.sendRoomNotifications(uuid, MESSAGE_NAME, {
                      data: {
                        _type: GLOBAL_MESSAGES,
                        message: parsed,
                      },
                    });

                    this.logger.debug('Dispatched global message to user: ' + uuid);
                  } else {
                    this.pubGlobalMessageClient.srem(GLOBAL_MESSAGES_LIST_KEY, id);
                  }
                },
            );
          });
        },
    );

  };
}
