import React from 'react'
import {render} from '@testing-library/react'
import SocketListener from './SocketListener'
import useSocketLayer, {ConnectionStates} from '../hooks/useSocketLayer'
import CatToolActions from '../actions/CatToolActions'
import SegmentActions from '../actions/SegmentActions'
import TranslationMatches from '../components/segments/utils/translationMatches'
import UserActions from '../actions/UserActions'
import Cookies from 'js-cookie'
import SHA256 from 'crypto-js/sha256'
import {http, HttpResponse} from 'msw'
import {waitFor} from '@testing-library/react'
import {mswServer} from '../../mocks/mswServer'
import AppDispatcher from '../stores/AppDispatcher'
import SegmentConstants from '../constants/SegmentConstants'
import SegmentStore from '../stores/SegmentStore'
import {resetSegmentSync} from './segmentSync'
import {getRemoteUpdate} from './remoteUpdates'
import {
  expectOwnBulkCompletions,
  hasOwnOrigin,
  resetSegmentSyncState,
} from './segmentSyncState'
import {ApplicationWrapperContext} from '../components/common/ApplicationWrapper/ApplicationWrapperContext'
import {handleQualityReportEvent, scheduleRefresh} from './qualityReportSync'

jest.mock('../hooks/useSocketLayer', () => ({
  __esModule: true,
  default: jest.fn(),
  ConnectionStates: {
    CONNECTING: 'CONNECTING',
    OPEN: 'OPEN',
    CLOSED: 'CLOSED',
    ERROR: 'ERROR',
  },
}))

jest.mock('../actions/CatToolActions')
jest.mock('../actions/SegmentActions')
jest.mock('../actions/UserActions')
jest.mock('./qualityReportSync')

describe('SocketListener', () => {
  const forceLogout = jest.fn()
  let eventHandlers

  const renderComponent = (props = {}) => {
    useSocketLayer.mockReturnValue({
      connectionState: ConnectionStates.OPEN,
      connectionError: null,
      closeConnection: jest.fn(),
      eventData: {},
    })

    render(
      <ApplicationWrapperContext.Provider value={{forceLogout}}>
        <SocketListener isAuthenticated userId={42} {...props} />
      </ApplicationWrapperContext.Provider>,
    )

    const lastCall =
      useSocketLayer.mock.calls[useSocketLayer.mock.calls.length - 1]
    eventHandlers = lastCall[3]
  }

  beforeEach(() => {
    // Most tests need the default mount; the few that remount pass their own props
    // eslint-disable-next-line testing-library/no-render-in-lifecycle
    renderComponent()
  })

  test('passes the eventHandlers map to useSocketLayer', () => {
    expect(typeof eventHandlers.disconnected).toBe('function')
    expect(useSocketLayer).toHaveBeenCalledWith(
      expect.objectContaining({
        path: '/sse/channel/updates/socket.io',
      }),
      expect.objectContaining({userId: '42', jobId: config.id_job}),
      true,
      expect.any(Object),
    )
  })

  test('disconnected marks the client as disconnected', () => {
    eventHandlers.disconnected()

    expect(CatToolActions.clientConnected).toHaveBeenCalledTimes(1)
    expect(CatToolActions.clientConnected).toHaveBeenCalledWith(false)
  })

  test('reconnected notifies the client reconnection', () => {
    eventHandlers.reconnected()

    expect(CatToolActions.clientReconnect).toHaveBeenCalledTimes(1)
  })

  test('force_reload triggers a forced reload via UserActions', () => {
    eventHandlers.force_reload()

    expect(UserActions.forceReload).toHaveBeenCalledTimes(1)
  })

  test('job_room_lost tells the user the link changed, until the page is reloaded', () => {
    eventHandlers.job_room_lost()

    expect(CatToolActions.addNotification).toHaveBeenCalledWith(
      expect.objectContaining({
        uid: 'job-room-lost',
        title: 'Live updates stopped',
        autoDismiss: false,
      }),
    )
  })

  test('quota_exceeded shows the lara quota exceeded warning', () => {
    eventHandlers.quota_exceeded()

    expect(CatToolActions.showLaraQuotaExceeded).toHaveBeenCalledTimes(1)
  })

  test('concordance forwards the result to SegmentActions', () => {
    const data = {id_segment: 7, matches: ['a']}
    eventHandlers.concordance(data)

    expect(SegmentActions.setConcordanceResult).toHaveBeenCalledWith(7, data)
  })

  test('logout calls forceLogout from ApplicationWrapperContext', () => {
    jest.spyOn(console, 'log').mockImplementation(() => {})

    eventHandlers.logout({reason: 'session_expired'})

    expect(forceLogout).toHaveBeenCalledTimes(1)
  })

  describe('segment enable/disable notifications', () => {
    // The two copies are specified together and must stay in step: the pair was
    // agreed on the task and only the disabled half was applied.
    test('segment_disabled marks the segment read-only and announces it', () => {
      eventHandlers.segment_disabled({id_segment: 7387})

      expect(SegmentActions.updateSegmentDisabledState).toHaveBeenCalledWith(
        7387,
        true,
      )
      expect(CatToolActions.addNotification).toHaveBeenCalledWith(
        expect.objectContaining({
          title: 'Segment translation disabled',
          text: 'The project owner has disabled editing for one or more segments. They are now read-only, grayed out, and cannot be edited.',
          uid: 'translation_disabled',
        }),
      )
    })

    test('segment_enabled clears the read-only state and announces it', () => {
      eventHandlers.segment_enabled({id_segment: 7387})

      expect(SegmentActions.updateSegmentDisabledState).toHaveBeenCalledWith(
        7387,
        false,
      )
      expect(CatToolActions.addNotification).toHaveBeenCalledWith(
        expect.objectContaining({
          title: 'Segment translation enabled',
          text: 'The project owner has re-enabled editing for one or more segments. They are no longer read-only and can be edited again.',
          uid: 'translation_enabled',
        }),
      )
    })
  })

  describe('global_messages', () => {
    const message = (fields = {}) => ({
      message: {
        token: 'release-1',
        expire: '2999-01-01T00:00:00Z',
        title: 'Welcome to the new <b>Matecat</b>!',
        message:
          'Write to <a href="mailto:info@matecat.com">info@matecat.com</a><script>window.hacked = true</script>',
        ...fields,
      },
    })
    const shown = () => CatToolActions.addNotification.mock.calls[0][0]

    afterEach(() => jest.restoreAllMocks())

    test('passes the server title and text on as HTML to render', () => {
      eventHandlers.global_messages(message())

      expect(shown()).toMatchObject({
        title: 'Welcome to the new <b>Matecat</b>!',
        text: expect.stringContaining('<a href="mailto:info@matecat.com">'),
        allowHtml: true,
        autoDismiss: false,
      })
    })

    test('only closing it with the X hides it for good', () => {
      const setCookie = jest.spyOn(Cookies, 'set').mockImplementation(() => {})
      eventHandlers.global_messages(message())

      shown().closeCallback(false)
      expect(setCookie).not.toHaveBeenCalled()

      shown().closeCallback(true)
      expect(setCookie).toHaveBeenCalledWith(
        'msg-release-1',
        '',
        expect.objectContaining({secure: true}),
      )
    })
  })

  describe('pending contributions', () => {
    beforeEach(() => {
      global.config = {...global.config, translation_matches_enabled: false}
      TranslationMatches.clearAllPendingContributions()
    })

    afterEach(() => TranslationMatches.clearAllPendingContributions())

    test('a contribution result frees its segment for a new request', () => {
      TranslationMatches.markContributionPending(101)
      TranslationMatches.markContributionPending(102)

      eventHandlers.contribution({id_segment: '101', matches: []})

      expect(TranslationMatches.isContributionPending(101)).toBe(false)
      expect(TranslationMatches.isContributionPending(102)).toBe(true)
    })

    test.each(['disconnected', 'reconnected'])(
      '%s frees every pending segment, since their results are lost',
      (event) => {
        TranslationMatches.markContributionPending(101)
        TranslationMatches.markContributionPending(102)

        eventHandlers[event]()

        expect(TranslationMatches.isContributionPending(101)).toBe(false)
        expect(TranslationMatches.isContributionPending(102)).toBe(false)
        expect(
          SegmentActions.clearAllPendingGlossaryRequests,
        ).toHaveBeenCalled()
      },
    )
  })

  describe('ack', () => {
    const originalBuildNumber = config.build_number

    afterEach(() => {
      config.build_number = originalBuildNumber
    })

    test('connects the client and skips the update notification when the version matches', () => {
      config.build_number = 42

      eventHandlers.ack({clientId: 'client-abc', serverVersion: 42})

      expect(config.id_client).toBe('client-abc')
      expect(CatToolActions.clientConnected).toHaveBeenCalledWith('client-abc')
      expect(CatToolActions.addNotification).not.toHaveBeenCalled()
    })

    test('shows an update notification when the server version differs', () => {
      config.build_number = 42

      eventHandlers.ack({clientId: 'client-abc', serverVersion: 43})

      expect(CatToolActions.addNotification).toHaveBeenCalledWith(
        expect.objectContaining({
          title: 'New update available!',
          type: 'warning',
        }),
      )
    })
  })

  describe('segment sync', () => {
    const segmentsUpdated = {
      _type: 'segments_updated',
      action: 'set_translation',
      action_id: 'a1',
      batch: {index: 1, total: 1},
      id_job: 7,
      job_first_segment: 100,
      job_last_segment: 199,
      origin: 'someone-elses-hash',
      actor: {uid: 2, full_name: 'Other translator'},
      as_of: '2026-12-14 10:00:00.000001',
      segments: [],
    }

    beforeEach(() => {
      global.config = {
        ...global.config,
        basepath: '/',
        id_job: '7',
        first_job_segment: '100',
        password: 'translate-pw',
        source_code: 'it-IT',
        target_code: 'en-GB',
        tag_projection_languages: {},
      }
      resetSegmentSync()
      resetSegmentSyncState()
      SegmentStore.removeAllSegments()
    })

    test('the editor, which has a job password, follows the writes of other people', () => {
      renderComponent({jobPassword: 'translate-pw'})

      eventHandlers.segments_updated(segmentsUpdated)

      expect(CatToolActions.addNotification).toHaveBeenCalledWith(
        expect.objectContaining({uid: 'co-editing-in-progress'}),
      )
    })

    test('a page without a job password ignores them', () => {
      renderComponent()

      eventHandlers.segments_updated(segmentsUpdated)

      expect(CatToolActions.addNotification).not.toHaveBeenCalled()
    })

    describe('on the quality report', () => {
      const issuesUpdated = {
        id_job: 7,
        job_first_segment: 100,
        action: 'issue_added',
        id_segment: 150,
      }
      const bulkCompleted = {
        id_job: 7,
        job_first_segment: 100,
        action: 'bulk_status',
        segment_ids: [150],
        status: 'APPROVED',
      }

      test('joins the job room with the job password', () => {
        renderComponent({jobPassword: 'qr-pw', qualityReport: true})

        expect(useSocketLayer).toHaveBeenLastCalledWith(
          expect.any(Object),
          expect.objectContaining({jobId: '7', jobPassword: 'qr-pw'}),
          true,
          expect.any(Object),
        )
      })

      test('hands the writes to the report instead of the editor', () => {
        renderComponent({jobPassword: 'qr-pw', qualityReport: true})

        eventHandlers.segments_updated(segmentsUpdated)
        eventHandlers.segment_issues_updated(issuesUpdated)
        eventHandlers.bulk_action_completed(bulkCompleted)

        expect(handleQualityReportEvent.mock.calls).toEqual([
          [segmentsUpdated],
          [issuesUpdated],
          [bulkCompleted],
        ])
        expect(CatToolActions.addNotification).not.toHaveBeenCalled()
      })

      test('a reconnection refreshes the report and reads no editor segments', async () => {
        let requested = 0
        mswServer.use(
          http.post('*/api/app/get-segments', () => {
            requested++
            return HttpResponse.json({files: {}})
          }),
        )
        renderComponent({jobPassword: 'qr-pw', qualityReport: true})

        eventHandlers.reconnected()
        await new Promise((resolve) => setTimeout(resolve, 50))

        expect(scheduleRefresh).toHaveBeenCalledTimes(1)
        expect(requested).toBe(0)
      })

      test('the editor does not hand its writes to the report', () => {
        renderComponent({jobPassword: 'translate-pw'})

        eventHandlers.segments_updated(segmentsUpdated)
        eventHandlers.reconnected()

        expect(handleQualityReportEvent).not.toHaveBeenCalled()
        expect(scheduleRefresh).not.toHaveBeenCalled()
      })
    })

    describe('after a reconnection', () => {
      let requested

      beforeEach(() => {
        requested = 0
        mswServer.use(
          http.post('*/api/app/get-segments', () => {
            requested++
            return HttpResponse.json({files: {}})
          }),
        )
        AppDispatcher.dispatch({
          actionType: SegmentConstants.ADD_SEGMENTS,
          segments: [
            {
              jid: '7',
              id_file: '1',
              sid: '100',
              segment: 'Source',
              segment_hash: 'hash100',
              translation: 'Target',
              status: 'TRANSLATED',
              warning: '0',
              source_chunk_lengths: [],
              target_chunk_lengths: {len: [0], statuses: ['TRANSLATED']},
              readonly: 'false',
              autopropagated_from: '0',
              repetitions_in_chunk: '1',
              notes: null,
              version_number: '0',
              metadata: [],
            },
          ],
          where: 'center',
        })
      })

      test('the editor reads the loaded segments again', async () => {
        renderComponent({jobPassword: 'translate-pw'})

        eventHandlers.reconnected()

        await waitFor(() => expect(requested).toBe(1))
      })

      test('a page without a job password does not', async () => {
        renderComponent()

        eventHandlers.reconnected()
        // Gives a request that was wrongly sent the time to leave
        await new Promise((resolve) => setTimeout(resolve, 50))

        expect(requested).toBe(0)
      })
    })

    test('the ack makes this tab recognise the echo of its own writes', () => {
      renderComponent({jobPassword: 'translate-pw'})
      const ownOrigin = SHA256('client-abc').toString()
      expect(hasOwnOrigin(ownOrigin)).toBe(false)

      eventHandlers.ack({clientId: 'client-abc', serverVersion: 42})

      expect(hasOwnOrigin(ownOrigin)).toBe(true)
    })

    test("the bulk bar hears when this tab's bulk status change is written", async () => {
      renderComponent({jobPassword: 'translate-pw'})
      eventHandlers.ack({clientId: 'client-abc', serverVersion: 42})
      const done = expectOwnBulkCompletions(1)

      eventHandlers.bulk_action_completed({
        action: 'bulk_status_change',
        id_job: config.id_job,
        job_first_segment: config.first_job_segment,
        origin: SHA256('client-abc').toString(),
        segment_ids: [],
      })

      await expect(done).resolves.toBe(true)
    })

    test('a dropped connection stops the wait, so the bulk bar reads the segments again', async () => {
      renderComponent({jobPassword: 'translate-pw'})
      eventHandlers.ack({clientId: 'client-abc', serverVersion: 42})
      const done = expectOwnBulkCompletions(1)

      eventHandlers.disconnected()

      await expect(done).resolves.toBe(false)
    })
  })

  describe('comments from other users', () => {
    const comment = (overrides = {}) => ({
      id: 9,
      id_job: 7,
      id_segment: 100,
      uid: 7,
      full_name: 'Ann Smith',
      is_anonymous: 0,
      message_type: 1,
      message: 'Please check this',
      ...overrides,
    })

    beforeEach(() => {
      global.config = {
        ...global.config,
        basepath: '/',
        id_job: '7',
        first_job_segment: '100',
        password: 'translate-pw',
        source_code: 'it-IT',
        target_code: 'en-GB',
        tag_projection_languages: {},
      }
      resetSegmentSync()
      resetSegmentSyncState()
      SegmentStore.removeAllSegments()
      AppDispatcher.dispatch({
        actionType: SegmentConstants.ADD_SEGMENTS,
        segments: [
          {
            jid: '7',
            id_file: '1',
            sid: '100',
            segment: 'Source',
            segment_hash: 'hash100',
            translation: 'Target',
            status: 'TRANSLATED',
            warning: '0',
            source_chunk_lengths: [],
            target_chunk_lengths: {len: [0], statuses: ['TRANSLATED']},
            readonly: 'false',
            autopropagated_from: '0',
            repetitions_in_chunk: '1',
            notes: null,
            version_number: '0',
            metadata: [],
          },
        ],
        where: 'center',
      })
    })

    test('the editor marks the segment another user comments on', () => {
      renderComponent({jobPassword: 'translate-pw'})

      eventHandlers.comment(comment())

      expect(getRemoteUpdate('100').change.notes).toEqual([
        'Comment added: “Please check this”',
      ])
    })

    test("the editor does not mark the user's own comment", () => {
      renderComponent({jobPassword: 'translate-pw'})

      eventHandlers.comment(comment({uid: 42}))

      expect(getRemoteUpdate('100')).toBeUndefined()
    })

    test('a page without a job password marks nothing', () => {
      renderComponent()

      eventHandlers.comment(comment())

      expect(getRemoteUpdate('100')).toBeUndefined()
    })

    test('the quality report marks nothing', () => {
      renderComponent({jobPassword: 'qr-pw', qualityReport: true})

      eventHandlers.comment(comment())

      expect(getRemoteUpdate('100')).toBeUndefined()
    })
  })
})
