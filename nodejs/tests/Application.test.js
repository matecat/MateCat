import jwt from 'jsonwebtoken';
import {describe, test, expect, beforeEach, vi} from 'vitest';
import {createAuthMiddleware, Application, verifiedRoomsFromClaims, isValidClientId} from '../src/Application.js';
import {RoomRevocations} from '../src/RoomRevocations.js';

vi.mock('../src/utils.js', () => ({
  logger: {
    info: vi.fn(),
    error: vi.fn(),
    debug: vi.fn(),
  },
  getWebSocketClientAddress: vi.fn(() => '1.2.3.4'),
}));

const ROOM = 'A1B2'.repeat(16);
const SECRET = 'test-secret-key';

function signToken(payload) {
  return jwt.sign(payload, SECRET, {algorithm: 'HS256'});
}

function mockSocket(overrides = {}) {
  return {
    handshake: {
      headers: {},
      auth: {},
      address: '127.0.0.1',
    },
    ...overrides,
  };
}

describe('createAuthMiddleware', () => {
  const log = {error: vi.fn(), info: vi.fn(), debug: vi.fn()};
  let middleware;
  const runMiddleware = (socket) => new Promise((resolve) => middleware(socket, resolve));

  beforeEach(() => {
    log.error.mockClear();
    middleware = createAuthMiddleware(SECRET, log);
  });

  test('authenticates from headers', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 42}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '42', 'x-uuid': 'abc-123'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.user_id).toBe('42');
    expect(socket.uuid).toBe('abc-123');
  });

  test('authenticates from handshake.auth fallback', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 7}});
    const socket = mockSocket({
      handshake: {
        headers: {},
        auth: {'x-token': token, 'x-userid': '7', 'x-uuid': 'def-456'},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.user_id).toBe('7');
    expect(socket.uuid).toBe('def-456');
  });

  test('rejects missing auth', async () => {
    const socket = mockSocket();

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication not provided');
  });

  test('rejects invalid JWT', async () => {
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': 'bad-token', 'x-userid': '1', 'x-uuid': 'x'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication error invalid JWT');
  });

  test('rejects invalid iss claim', async () => {
    const token = signToken({iss: 'bogus', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '1', 'x-uuid': 'x'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication error invalid iss claim');
  });

  test.each([
    ['a user id room', '42'],
    ['a job room', 'A1B2'.repeat(16)],
    ['a prefixed job room', 'job:99'],
    ['a project room', 'project:7'],
  ])('rejects a uuid that names %s, before checking the token', async (_label, uuid) => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '1', 'x-uuid': uuid},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication error invalid uuid');
    expect(socket.uuid).toBeUndefined();
  });

  test.each([
    ['a v4 uuid', '0b6f6c1e-2d3a-4c5b-8e9f-0a1b2c3d4e5f'],
    ['the aligner fallback id', '1797004088123-9f3a2b7c'],
    ['a lowercase 64-hex string', 'a1b2'.repeat(16)],
  ])('accepts %s as a client id', (_label, uuid) => {
    expect(isValidClientId(uuid)).toBe(true);
  });

  test.each([
    ['empty', ''],
    ['too long', 'a'.repeat(129)],
    ['spaces', 'a b'],
  ])('refuses a client id that is %s', (_label, uuid) => {
    expect(isValidClientId(uuid)).toBe(false);
  });

  test('rejects uid mismatch', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 42}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '999', 'x-uuid': 'x'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication error invalid user id');
  });

  test('sets jobId when x-jobid present', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {
          'x-token': token,
          'x-userid': '1',
          'x-uuid': 'u1',
          'x-jobid': '55',
        },
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.jobId).toBe('legacy-job:55');
  });

  test.each([
    ['a job room hash', 'A1B2'.repeat(16)],
    ['a verified job room', 'job:99'],
    ['a non-numeric id', '55abc'],
    ['zero', '0'],
  ])('joins no legacy room when x-jobid or x-projectid is %s', async (_label, id) => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '1', 'x-uuid': 'u1', 'x-jobid': id, 'x-projectid': id},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.jobId).toBeUndefined();
    expect(socket.projectId).toBeUndefined();
  });

  test('joins the uid from the signed claim, not the header', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '1' + 'A1B2'.repeat(16), 'x-uuid': 'u1'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.user_id).toBe('1');
  });

  test('does not set jobId when x-jobid absent', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '1', 'x-uuid': 'u1'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.jobId).toBeUndefined();
  });

  test('sets projectId when x-projectid present', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {
          'x-token': token,
          'x-userid': '1',
          'x-uuid': 'u1',
          'x-projectid': '123',
        },
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.projectId).toBe('legacy-project:123');
  });

  test('does not set projectId when x-projectid absent', async () => {
    const token = signToken({iss: 'matecat', matecat: {uid: 1}});
    const socket = mockSocket({
      handshake: {
        headers: {'x-token': token, 'x-userid': '1', 'x-uuid': 'u1'},
        auth: {},
        address: '127.0.0.1',
      },
    });

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.projectId).toBeUndefined();
  });

  // The handshake auth object is parsed JSON: a field can be an object whose toString is not a
  // function. A throw here would be an unhandled rejection that ends the worker.
  const unstringable = {toString: 0};
  const authSocket = (auth) => mockSocket({handshake: {headers: {}, auth, address: '127.0.0.1'}});
  const validAuth = (overrides = {}) => ({
    'x-token': signToken({iss: 'matecat', matecat: {uid: 1}}),
    'x-userid': '1',
    'x-uuid': 'u1',
    ...overrides,
  });

  test.each([
    ['an object without a callable toString', unstringable],
    ['an array', ['abc-123']],
    ['a number', 123],
  ])('refuses an x-uuid that is %s, before checking the token', async (_label, uuid) => {
    const verify = vi.spyOn(jwt, 'verify');
    const socket = authSocket(validAuth({'x-uuid': uuid}));

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication error invalid uuid');
    expect(verify).not.toHaveBeenCalled();
    expect(socket.uuid).toBeUndefined();
    verify.mockRestore();
  });

  test.each(['x-userid', 'x-jobid', 'x-projectid'])(
      'refuses a handshake whose %s is an object, before checking the token',
      async (field) => {
        const socket = authSocket(validAuth({[field]: unstringable}));

        const err = await runMiddleware(socket);
        expect(err).toBeInstanceOf(Error);
        expect(err.message).toBe('Authentication error malformed handshake');
        expect(socket.user_id).toBeUndefined();
      },
  );

  test('refuses an x-token that is an object as an invalid JWT', async () => {
    const socket = authSocket(validAuth({'x-token': unstringable}));

    const err = await runMiddleware(socket);
    expect(err).toBeInstanceOf(Error);
    expect(err.message).toBe('Authentication error invalid JWT');
  });

  test.each([
    ['numeric ids', {'x-jobid': 55, 'x-projectid': 123}, 'legacy-job:55', 'legacy-project:123'],
    ['null ids', {'x-jobid': null, 'x-projectid': null}, undefined, undefined],
    ['false and zero ids', {'x-jobid': false, 'x-projectid': 0}, undefined, undefined],
  ])('accepts %s in the handshake auth', async (_label, ids, jobId, projectId) => {
    const socket = authSocket(validAuth(ids));

    const err = await runMiddleware(socket);
    expect(err).toBeUndefined();
    expect(socket.uuid).toBe('u1');
    expect(socket.jobId).toBe(jobId);
    expect(socket.projectId).toBe(projectId);
  });

  test('refuses the handshake, without throwing, when authentication throws', () => {
    const verify = vi.spyOn(jwt, 'verify').mockReturnValue({
      get iss() {
        throw new TypeError('boom');
      },
    });
    const next = vi.fn();

    expect(() => middleware(authSocket(validAuth()), next)).not.toThrow();
    expect(next).toHaveBeenCalledTimes(1);
    expect(next.mock.calls[0][0]).toBeInstanceOf(Error);
    expect(next.mock.calls[0][0].message).toBe('Authentication error');
    expect(log.error).toHaveBeenCalledWith(['Authentication error unexpected failure', expect.any(TypeError)]);
    verify.mockRestore();
  });
});

// --- Application constructor + instance method tests ---

function createMockRedis() {
  const instance = {
    on: vi.fn(),
    duplicate: vi.fn(),
    smembers: vi.fn(),
    get: vi.fn(),
    srem: vi.fn(),
  };
  instance.duplicate.mockReturnValue(instance);
  return vi.fn(function () {
    return instance;
  });
}

function createMockSocketIO() {
  const server = {
    use: vi.fn(),
    on: vi.fn(),
    emit: vi.fn(),
    to: vi.fn(() => ({emit: vi.fn()})),
  };
  return {Server: vi.fn(function () {
    return server;
  }), server};
}

function createMockDeps() {
  const RedisMock = createMockRedis();
  const {Server: ServerMock, server: ioServer} = createMockSocketIO();
  return {
    Redis: RedisMock,
    Server: ServerMock,
    setupWorker: vi.fn(),
    createAdapter: vi.fn(),
    Reader: vi.fn(),
    MessageHandler: vi.fn(function () {
      return {onReceive: vi.fn()};
    }),
    logger: {info: vi.fn(), error: vi.fn(), debug: vi.fn()},
    _ioServer: ioServer,
    _redisInstance: new RedisMock(),
  };
}

function buildApp(deps) {
  const d = deps || createMockDeps();
  const app = new Application(
      {},
      {read_queue: 'test-q', connectOptions: {brokerURL: 'ws://localhost'}},
      {
        redis: {},
        path: '/ws',
        allowedOrigins: '*',
        authSecretKey: SECRET,
        workerId: 1,
        serverVersion: '1.0.0',
      },
      d,
  );
  return {app, deps: d};
}

describe('verified rooms', () => {
  const log = {error: vi.fn(), info: vi.fn(), debug: vi.fn()};
  const runMiddleware = (middleware, socket) => new Promise((resolve) => middleware(socket, resolve));
  const socketWithToken = (claims, extraHeaders = {}) => mockSocket({
    handshake: {
      headers: {'x-token': signToken({iss: 'matecat', matecat: claims}), 'x-userid': '42', 'x-uuid': 'tab-1', ...extraHeaders},
      auth: {},
      address: '127.0.0.1',
    },
  });

  test('builds the job, project and hashed job rooms from the signed claims', () => {
    expect(verifiedRoomsFromClaims({uid: 42, id_job: 99, id_project: 7, room: ROOM}))
        .toEqual(['job:99', 'project:7', ROOM]);
  });

  test.each([
    ['no job claims', {uid: 42}],
    ['string ids', {uid: 42, id_job: '99', id_project: '7'}],
    ['the old chunk room claim', {uid: 42, chunk_room: 'chunk:99:1000'}],
    ['a room that is another kind of room', {uid: 42, room: 'job:99'}],
    ['a malformed hash', {uid: 42, room: 'A1B2'.repeat(15)}],
  ])('gives no room for %s', (_label, claims) => {
    expect(verifiedRoomsFromClaims(claims)).toEqual([]);
  });

  test('takes the rooms from the token, not from the headers the browser sends', async () => {
    const socket = socketWithToken({uid: 42, id_job: 99, id_project: 7, room: ROOM}, {'x-jobid': '5', 'x-projectid': '6'});

    const err = await runMiddleware(createAuthMiddleware(SECRET, log, false), socket);

    expect(err).toBeUndefined();
    expect(socket.verifiedRooms).toEqual(['job:99', 'project:7', ROOM]);
    expect(socket.jobId).toBeUndefined();
    expect(socket.projectId).toBeUndefined();
  });

  test('still records the unverified ids while unverified rooms are allowed', async () => {
    const socket = socketWithToken({uid: 42}, {'x-jobid': '5', 'x-projectid': '6'});

    await runMiddleware(createAuthMiddleware(SECRET, log, true), socket);

    expect(socket.verifiedRooms).toEqual([]);
    expect(socket.jobId).toBe('legacy-job:5');
    expect(socket.projectId).toBe('legacy-project:6');
  });
});

describe('Application constructor', () => {
  test('creates Redis clients', () => {
    const {deps} = buildApp();
    expect(deps.Redis).toHaveBeenCalled();
  });

  test('creates socket.io server with correct options', () => {
    const {deps} = buildApp();
    expect(deps.Server).toHaveBeenCalledWith(
        {},
        expect.objectContaining({path: '/ws', pingTimeout: 5000}),
    );
  });

  test('calls setupWorker', () => {
    const {deps} = buildApp();
    expect(deps.setupWorker).toHaveBeenCalled();
  });

  test('registers auth middleware', () => {
    const {deps} = buildApp();
    expect(deps._ioServer.use).toHaveBeenCalledWith(expect.any(Function));
  });

  test('creates Reader with queue name', () => {
    const {deps} = buildApp();
    expect(deps.Reader).toHaveBeenCalledWith(
        'test-q',
        {brokerURL: 'ws://localhost'},
        expect.any(Function),
    );
  });

  test('creates MessageHandler with app reference', () => {
    const {deps} = buildApp();
    expect(deps.MessageHandler).toHaveBeenCalledWith(expect.any(Application));
  });
});

describe('Application.start', () => {
  test('registers connection handler and returns this', () => {
    const {app, deps} = buildApp();
    const result = app.start();
    expect(result).toBe(app);
    expect(deps._ioServer.on).toHaveBeenCalledWith('connection', expect.any(Function));
  });

  test('connection handler joins rooms and emits ack', () => {
    const {app, deps} = buildApp();
    app.start();

    const connectionHandler = deps._ioServer.on.mock.calls.find(c => c[0] === 'connection')[1];
    const socket = {
      id: 'sock-1',
      user_id: '42',
      uuid: 'u-abc',
      jobId: '99',
      projectId: '123',
      clientAddress: null,
      join: vi.fn(),
      emit: vi.fn(),
      on: vi.fn(),
    };

    connectionHandler(socket);

    expect(socket.join).toHaveBeenCalledWith(['42', 'u-abc']);
    expect(socket.join).toHaveBeenCalledWith('99');
    expect(socket.join).toHaveBeenCalledWith('123');
    expect(socket.emit).toHaveBeenCalledWith('message', expect.objectContaining({
      data: expect.objectContaining({_type: 'ack', clientId: 'u-abc'}),
    }));
  });

  test('connection handler joins the verified rooms', () => {
    const {app, deps} = buildApp();
    app.start();

    const connectionHandler = deps._ioServer.on.mock.calls.find(c => c[0] === 'connection')[1];
    const socket = {
      id: 'sock-2',
      user_id: '42',
      uuid: 'u-abc',
      verifiedRooms: ['job:99', 'project:7', ROOM],
      clientAddress: null,
      join: vi.fn(),
      emit: vi.fn(),
      on: vi.fn(),
    };

    connectionHandler(socket);

    expect(socket.join).toHaveBeenCalledWith(['42', 'u-abc', 'job:99', 'project:7', ROOM]);
  });

  test('connection handler skips jobId room when absent', () => {
    const {app, deps} = buildApp();
    app.start();

    const connectionHandler = deps._ioServer.on.mock.calls.find(c => c[0] === 'connection')[1];
    const socket = {
      id: 'sock-2',
      user_id: '1',
      uuid: 'u-x',
      clientAddress: null,
      join: vi.fn(),
      emit: vi.fn(),
      on: vi.fn(),
    };

    connectionHandler(socket);
    expect(socket.join).toHaveBeenCalledTimes(1);
    expect(socket.join).toHaveBeenCalledWith(['1', 'u-x']);
  });

  test('connection handler skips projectId room when absent', () => {
    const {app, deps} = buildApp();
    app.start();

    const connectionHandler = deps._ioServer.on.mock.calls.find(c => c[0] === 'connection')[1];
    const socket = {
      id: 'sock-3',
      user_id: '1',
      uuid: 'u-y',
      jobId: '99',
      clientAddress: null,
      join: vi.fn(),
      emit: vi.fn(),
      on: vi.fn(),
    };

    connectionHandler(socket);
    expect(socket.join).toHaveBeenCalledTimes(2);
    expect(socket.join).toHaveBeenCalledWith(['1', 'u-y']);
    expect(socket.join).toHaveBeenCalledWith('99');
  });
});

describe('job room revocation at the handshake', () => {
  const log = {error: vi.fn(), info: vi.fn()};
  const runMiddleware = (middleware, socket) => new Promise((resolve) => middleware(socket, resolve));
  const socketWithToken = (claims) => mockSocket({
    handshake: {
      headers: {'x-token': signToken({iss: 'matecat', matecat: claims}), 'x-userid': '42', 'x-uuid': 'tab-1'},
      auth: {},
      address: '127.0.0.1',
    },
  });
  const jobClaims = (issuedAt) => ({uid: 42, id_job: 99, id_project: 55, room: ROOM, room_issued_at: issuedAt});
  const revokedAt = (value) => ({revokedAt: vi.fn(() => value)});

  test('keeps the job rooms of a token issued after the last revocation', async () => {
    const revocations = revokedAt(Promise.resolve(1000));
    const socket = socketWithToken(jobClaims(1001));

    const err = await runMiddleware(createAuthMiddleware(SECRET, log, true, revocations), socket);

    expect(err).toBeUndefined();
    expect(revocations.revokedAt).toHaveBeenCalledWith(ROOM);
    expect(socket.verifiedRooms).toEqual(['job:99', 'project:55', ROOM]);
  });

  test.each([
    ['before the revocation', 999],
    ['in the same millisecond', 1000],
    ['with no issue time', undefined],
  ])('drops the job rooms of a token issued %s, and keeps the user', async (_label, issuedAt) => {
    const socket = socketWithToken(jobClaims(issuedAt));

    const err = await runMiddleware(createAuthMiddleware(SECRET, log, true, revokedAt(Promise.resolve(1000))), socket);

    expect(err).toBeUndefined();
    expect(socket.verifiedRooms).toEqual([]);
    expect(socket.user_id).toBe('42');
  });

  test('keeps the job rooms when the room was not revoked lately', async () => {
    const socket = socketWithToken(jobClaims(5));

    await runMiddleware(createAuthMiddleware(SECRET, log, true, revokedAt(Promise.resolve(null))), socket);

    expect(socket.verifiedRooms).toEqual(['job:99', 'project:55', ROOM]);
  });

  test('drops the job rooms when the revocation cannot be read', async () => {
    log.error.mockClear();
    const socket = socketWithToken(jobClaims(5000));

    const err = await runMiddleware(createAuthMiddleware(SECRET, log, true, revokedAt(Promise.reject(new Error('redis down')))), socket);

    expect(err).toBeUndefined();
    expect(socket.verifiedRooms).toEqual([]);
    expect(log.error).toHaveBeenCalledWith(['Socket joined without its job rooms: the revocation could not be read', expect.any(Error)]);
  });

  test('asks nothing for a token without a job room', async () => {
    const revocations = revokedAt(Promise.resolve(1000));
    const socket = socketWithToken({uid: 42});

    const err = await runMiddleware(createAuthMiddleware(SECRET, log, true, revocations), socket);

    expect(err).toBeUndefined();
    expect(revocations.revokedAt).not.toHaveBeenCalled();
    expect(socket.verifiedRooms).toEqual([]);
  });
});

describe('RoomRevocations', () => {
  test('keeps the revocation time for twice the token lifetime, and reads it back', async () => {
    const redis = {set: vi.fn(() => Promise.resolve('OK')), get: vi.fn(() => Promise.resolve('1765800000123'))};
    const revocations = new RoomRevocations(redis);

    await revocations.record(ROOM, 1765800000123);

    expect(redis.set).toHaveBeenCalledWith('socket_job_room_revoked_at:' + ROOM, '1765800000123', 'PX', 120000);
    await expect(revocations.revokedAt(ROOM)).resolves.toBe(1765800000123);
    expect(redis.get).toHaveBeenCalledWith('socket_job_room_revoked_at:' + ROOM);
  });

  test('answers null for a room not revoked lately', async () => {
    const revocations = new RoomRevocations({get: vi.fn(() => Promise.resolve(null))});

    await expect(revocations.revokedAt(ROOM)).resolves.toBeNull();
  });
});

describe('Application.disconnectRoom', () => {
  test('disconnects the sockets of the room without closing their connection', () => {
    const {app} = buildApp();
    const disconnectSockets = vi.fn();
    app._socketIOServer.in = vi.fn(() => ({disconnectSockets}));

    app.disconnectRoom('ROOM');

    expect(app._socketIOServer.in).toHaveBeenCalledWith('ROOM');
    // false: the connection stays open, so the message sent to the room just before is delivered.
    expect(disconnectSockets).toHaveBeenCalledWith(false);
  });
});

describe('Application.dispatchGlobalMessages', () => {
  test('dispatches valid messages to room', () => {
    const {app} = buildApp();
    const emitMock = vi.fn();
    app._socketIOServer.to = vi.fn(() => ({emit: emitMock}));

    app.pubGlobalMessageClient.smembers.mockImplementation((key, cb) => {
      cb(null, ['msg-1']);
    });
    app.pubGlobalMessageClient.get.mockImplementation((key, cb) => {
      cb(null, JSON.stringify({alert: 'hello'}));
    });

    app.dispatchGlobalMessages('user-uuid');

    expect(app._socketIOServer.to).toHaveBeenCalledWith('user-uuid');
    expect(emitMock).toHaveBeenCalledWith('message', {
      data: {_type: 'global_messages', message: {alert: 'hello'}},
    });
  });

  test('handles smembers error', () => {
    const {app, deps} = buildApp();
    app.pubGlobalMessageClient.smembers.mockImplementation((key, cb) => {
      cb(new Error('redis down'), null);
    });

    app.dispatchGlobalMessages('user-uuid');
    expect(deps.logger.error).toHaveBeenCalledWith(
        'Failed to fetch global message ids',
        expect.any(Error),
    );
  });

  test('handles get error', () => {
    const {app, deps} = buildApp();
    app.pubGlobalMessageClient.smembers.mockImplementation((key, cb) => {
      cb(null, ['msg-1']);
    });
    app.pubGlobalMessageClient.get.mockImplementation((key, cb) => {
      cb(new Error('timeout'), null);
    });

    app.dispatchGlobalMessages('user-uuid');
    expect(deps.logger.error).toHaveBeenCalledWith(
        'Failed to fetch global message element',
        expect.any(Error),
    );
  });

  test('removes stale id when element is null', () => {
    const {app} = buildApp();
    app.pubGlobalMessageClient.smembers.mockImplementation((key, cb) => {
      cb(null, ['stale-id']);
    });
    app.pubGlobalMessageClient.get.mockImplementation((key, cb) => {
      cb(null, null);
    });

    app.dispatchGlobalMessages('user-uuid');
    expect(app.pubGlobalMessageClient.srem).toHaveBeenCalledWith(
        'global_message_list_ids', 'stale-id',
    );
  });

  test('handles corrupt JSON in element', () => {
    const {app, deps} = buildApp();
    app.pubGlobalMessageClient.smembers.mockImplementation((key, cb) => {
      cb(null, ['bad-json']);
    });
    app.pubGlobalMessageClient.get.mockImplementation((key, cb) => {
      cb(null, 'not{json');
    });

    app.dispatchGlobalMessages('user-uuid');
    expect(deps.logger.error).toHaveBeenCalledWith(
        'Failed to parse global message element',
        expect.objectContaining({id: 'bad-json'}),
    );
  });
});
