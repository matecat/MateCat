import {describe, test, expect, beforeEach, afterEach, vi} from 'vitest';
import {MessageHandler, notifyUpgrade} from '../src/amq/MessageHandler.js';
import {logger} from '../src/utils.js';

const ROOM = 'A1B2'.repeat(16);

vi.mock('../src/utils.js', () => ({
  logger: {
    info: vi.fn(),
    error: vi.fn(),
    debug: vi.fn(),
  },
}));

function mockApp() {
  return {
    sendBroadcastServiceMessage: vi.fn(),
    sendRoomNotifications: vi.fn(),
    disconnectRoom: vi.fn(),
    roomRevocations: {record: vi.fn(() => Promise.resolve('OK'))},
    _socketIOServer: {disconnectSockets: vi.fn()},
  };
}

describe('MessageHandler.onReceive', () => {
  let app, handler;

  beforeEach(() => {
    app = mockApp();
    handler = new MessageHandler(app);
  });

  test('rejects malformed message without data.payload', () => {
    handler.onReceive({_type: 'comment', data: {}});
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
    expect(app.sendBroadcastServiceMessage).not.toHaveBeenCalled();
  });

  test('rejects message with no data at all', () => {
    handler.onReceive({_type: 'comment'});
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('routes LOGOUT to uid room', () => {
    handler.onReceive({
      _type: 'logout',
      data: {uid: 42, payload: {foo: 'bar'}},
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        '42', 'message', {data: {foo: 'bar', _type: 'logout'}},
    );
  });

  test('routes comment to the verified job room and the legacy room', () => {
    handler.onReceive({
      _type: 'comment',
      data: {id_job: 99, payload: {text: 'hi'}},
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        ['job:99', 'legacy-job:99'], 'message', {data: {text: 'hi', _type: 'comment'}},
    );
  });

  test('routes quota_exceeded to the verified job room and the legacy room', () => {
    handler.onReceive({
      _type: 'quota_exceeded',
      data: {id_job: 77, payload: {limit: 100}},
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        ['job:77', 'legacy-job:77'], 'message', {data: {limit: 100, _type: 'quota_exceeded'}},
    );
  });

  test('routes default type to id_client room', () => {
    handler.onReceive({
      _type: 'contribution',
      data: {id_client: 'abc-123', payload: {result: 'ok'}},
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        'abc-123', 'message', {data: {result: 'ok', _type: 'contribution'}},
    );
  });

  test('returns early when default type missing id_client', () => {
    handler.onReceive({
      _type: 'contribution',
      data: {payload: {result: 'ok'}},
    });
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('logs only the type of a message it cannot route, never its data', () => {
    logger.error.mockClear();
    handler.onReceive({
      _type: 'some_future_event',
      data: {payload: {segments: [{translation: 'secret text'}]}},
    });
    expect(logger.error).toHaveBeenCalledWith('Missing id_client in AMQ message', {type: 'some_future_event'});
  });

  test.each(['segments_updated', 'segment_issues_updated', 'comment'])(
      'logs the type and room of a routed %s message, never its payload', (type) => {
        logger.debug.mockClear();
        handler.onReceive({
          _type: type,
          data: {id_job: 99, room: ROOM, payload: {segments: [{translation: 'secret text'}], message: 'secret text'}},
        });
        expect(app.sendRoomNotifications).toHaveBeenCalled();
        expect(JSON.stringify(logger.debug.mock.calls)).not.toContain('secret text');
        expect(logger.debug).toHaveBeenCalledWith(['Sending message to room', 'message', expect.anything(), {type}]);
      });

  test.each([
    ['comment', 'Missing id_job in AMQ message', {payload: {message: 'secret text'}}],
    ['segment_disabled', 'Missing id_project in AMQ message', {payload: {message: 'secret text'}}],
  ])('logs only the type of a %s message missing its id', (type, error, data) => {
    logger.error.mockClear();
    handler.onReceive({_type: type, data});
    expect(logger.error).toHaveBeenCalledWith(error, {type});
  });

  test('logs only the type of a message without a payload, never its data', () => {
    logger.error.mockClear();
    handler.onReceive({_type: 'comment', data: {id_job: 99, message: 'secret text', full_name: 'secret name'}});
    expect(logger.error).toHaveBeenCalledWith('Malformed AMQ message: missing data.payload', {type: 'comment'});
    expect(JSON.stringify(logger.error.mock.calls)).not.toContain('secret');
  });

  test('routes segment_disabled to the verified project room and the legacy room', () => {
    handler.onReceive({
      _type: 'segment_disabled',
      data: {id_project: 55, payload: {id_segment: 7, id_job: 99, disabled: true}},
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        ['project:55', 'legacy-project:55'], 'message', {data: {id_segment: 7, id_job: 99, disabled: true, _type: 'segment_disabled'}},
    );
  });

  test('routes segment_enabled to the verified project room and the legacy room', () => {
    handler.onReceive({
      _type: 'segment_enabled',
      data: {id_project: 55, payload: {id_segment: 7, id_job: 99, disabled: false}},
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        ['project:55', 'legacy-project:55'], 'message', {data: {id_segment: 7, id_job: 99, disabled: false, _type: 'segment_enabled'}},
    );
  });

  test('returns early when segment_disabled missing id_project', () => {
    handler.onReceive({
      _type: 'segment_disabled',
      data: {payload: {id_segment: 7}},
    });
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('returns early when segment_enabled missing id_project', () => {
    handler.onReceive({
      _type: 'segment_enabled',
      data: {payload: {id_segment: 7}},
    });
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('routes bulk_action_completed to the job rooms', () => {
    handler.onReceive({
      _type: 'bulk_action_completed',
      data: {
        id_job: 99,
        payload: {action: 'replace_all', id_job: 99, job_first_segment: 1, job_last_segment: 9, origin: 'hash', segment_ids: [1, 2], status: null},
      },
    });
    expect(app.sendRoomNotifications).toHaveBeenCalledTimes(1);
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        ['job:99', 'legacy-job:99'], 'message', {
          data: {
            action: 'replace_all',
            id_job: 99,
            job_first_segment: 1,
            job_last_segment: 9,
            origin: 'hash',
            segment_ids: [1, 2],
            status: null,
            _type: 'bulk_action_completed',
          },
        },
    );
  });

  test('returns early when bulk_action_completed missing id_job', () => {
    handler.onReceive({
      _type: 'bulk_action_completed',
      data: {id_client: 'tab-1', payload: {action: 'replace_all', segment_ids: []}},
    });
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('routes job events to the verified room only once unverified rooms are turned off', () => {
    app.options = {allowUnverifiedRooms: false};
    handler.onReceive({_type: 'comment', data: {id_job: 99, payload: {text: 'hi'}}});
    handler.onReceive({_type: 'segment_disabled', data: {id_project: 55, payload: {id_segment: 7}}});
    expect(app.sendRoomNotifications).toHaveBeenNthCalledWith(1, ['job:99'], 'message', expect.anything());
    expect(app.sendRoomNotifications).toHaveBeenNthCalledWith(2, ['project:55'], 'message', expect.anything());
  });

  test.each(['segments_updated', 'segment_issues_updated'])(
      'routes %s to the hashed job room PHP names, never to a legacy room', (type) => {
        handler.onReceive({
          _type: type,
          data: {id_job: 99, room: ROOM, payload: {id_job: 99, job_first_segment: 1, job_last_segment: 9}},
        });
        expect(app.sendRoomNotifications).toHaveBeenCalledTimes(1);
        expect(app.sendRoomNotifications).toHaveBeenCalledWith(
            ROOM, 'message', {data: {id_job: 99, job_first_segment: 1, job_last_segment: 9, _type: type}},
        );
      });

  test.each([
    ['missing', undefined],
    ['a bare job id', '99'],
    ['a job room', 'job:99'],
    ['the old chunk room', 'chunk:99:1000'],
    ['a lowercase hash', 'a1b2'.repeat(16)],
    ['a short hash', 'A1B2'.repeat(15)],
  ])('drops segments_updated whose room is %s', (_label, room) => {
    handler.onReceive({_type: 'segments_updated', data: {id_job: 99, room, payload: {segments: []}}});
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('records the revocation, tells the job room its password changed, then disconnects it', async () => {
    await handler.onReceive({_type: 'job_room_revoked', data: {room: ROOM, revoked_at: 1765800000123, payload: {id_job: 99}}});

    // Recorded before anyone is disconnected, so a socket that reconnects at once is checked against it.
    expect(app.roomRevocations.record).toHaveBeenCalledWith(ROOM, 1765800000123);
    expect(app.roomRevocations.record.mock.invocationCallOrder[0])
        .toBeLessThan(app.disconnectRoom.mock.invocationCallOrder[0]);
    expect(app.sendRoomNotifications).toHaveBeenCalledTimes(1);
    expect(app.sendRoomNotifications).toHaveBeenCalledWith(
        ROOM, 'message', {data: {id_job: 99, _type: 'job_room_revoked'}},
    );
    expect(app.disconnectRoom).toHaveBeenCalledTimes(1);
    expect(app.disconnectRoom).toHaveBeenCalledWith(ROOM);
    // Told first: a socket disconnected before the message would never learn why.
    expect(app.sendRoomNotifications.mock.invocationCallOrder[0])
        .toBeLessThan(app.disconnectRoom.mock.invocationCallOrder[0]);
  });

  test('still empties the room when the revocation cannot be recorded', async () => {
    logger.error.mockClear();
    app.roomRevocations.record = vi.fn(() => Promise.reject(new Error('redis down')));

    await handler.onReceive({_type: 'job_room_revoked', data: {room: ROOM, revoked_at: 1765800000123, payload: {id_job: 99}}});

    expect(logger.error).toHaveBeenCalledWith(['Job room revocation not recorded', {room: ROOM}, expect.any(Error)]);
    expect(app.disconnectRoom).toHaveBeenCalledWith(ROOM);
  });

  test('still empties the room when the message names no revocation time', async () => {
    logger.error.mockClear();

    await handler.onReceive({_type: 'job_room_revoked', data: {room: ROOM, payload: {id_job: 99}}});

    expect(app.roomRevocations.record).not.toHaveBeenCalled();
    expect(logger.error).toHaveBeenCalledWith(['Job room revocation not recorded', {room: ROOM}, expect.any(Error)]);
    expect(app.disconnectRoom).toHaveBeenCalledWith(ROOM);
  });

  test.each([
    ['missing', undefined],
    ['a job room', 'job:99'],
    ['a user room', '42'],
    ['a lowercase hash', 'a1b2'.repeat(16)],
  ])('revokes no room when the room is %s', (_label, room) => {
    handler.onReceive({_type: 'job_room_revoked', data: {room, payload: {id_job: 99}}});

    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
    expect(app.disconnectRoom).not.toHaveBeenCalled();
    expect(logger.error).toHaveBeenCalledWith(
        'Missing or invalid job room in AMQ message', {type: 'job_room_revoked', room},
    );
  });

  test('broadcasts GLOBAL_MESSAGES', () => {
    handler.onReceive({
      _type: 'global_messages',
      data: {payload: {alert: 'maintenance'}},
    });
    expect(app.sendBroadcastServiceMessage).toHaveBeenCalledWith(
        'message', {data: {alert: 'maintenance', _type: 'global_messages'}},
    );
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });

  test('RELOAD broadcasts and returns', () => {
    handler.onReceive({
      _type: 'force_reload',
      data: {payload: {info: 'reload'}},
    });
    expect(app.sendBroadcastServiceMessage).toHaveBeenCalled();
    expect(app.sendRoomNotifications).not.toHaveBeenCalled();
  });
});

describe('notifyUpgrade', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  test('broadcasts RELOAD without scheduling exit when isRebooting=false', () => {
    const app = mockApp();
    notifyUpgrade(app, false);
    expect(app.sendBroadcastServiceMessage).toHaveBeenCalledWith(
        'message',
        expect.objectContaining({_type: 'force_reload'}),
    );
    vi.advanceTimersByTime(5000);
    expect(app._socketIOServer.disconnectSockets).not.toHaveBeenCalled();
  });

  test('broadcasts UPGRADE and disconnects when isRebooting=true', () => {
    const mockExit = vi.spyOn(process, 'exit').mockImplementation(() => {});
    const app = mockApp();
    notifyUpgrade(app, true);
    expect(app.sendBroadcastServiceMessage).toHaveBeenCalledWith(
        'message',
        expect.objectContaining({_type: 'upgrade'}),
    );
    vi.advanceTimersByTime(1000);
    expect(app._socketIOServer.disconnectSockets).toHaveBeenCalledWith(true);
    vi.advanceTimersByTime(500);
    expect(mockExit).toHaveBeenCalledWith(0);
    mockExit.mockRestore();
  });
});
