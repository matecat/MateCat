import React from 'react'
import AppDispatcher from '../stores/AppDispatcher'
import SegmentConstants from '../constants/SegmentConstants'
import SegmentStore from '../stores/SegmentStore'
import CatToolActions from '../actions/CatToolActions'
import SegmentActions from '../actions/SegmentActions'
import {
  REVISE_STEP_NUMBER,
  SEGMENTS_STATUS,
  splittedTranslationPlaceholder,
} from '../constants/Constants'
import {
  flushPending,
  handleBulkActionCompleted,
  handleCommentFromSocket,
  handleSegmentIssuesUpdated,
  handleSegmentsUpdated,
  isForOpenChunk,
  resetSegmentSync,
  resyncLoadedSegments,
  loadLatestVersion,
  setOwnUid,
  startSegmentSync,
} from './segmentSync'
import * as setTranslationUtil from '../setTranslationUtil'
import * as notificationActions from '../actions/notificationActions'
import {
  expectOwnBulkCompletions,
  newBulkRequestId,
  recordAsOf,
  registerClientId,
  resetSegmentSyncState,
  setSocketReady,
} from './segmentSyncState'
import {getRemoteUpdate} from './remoteUpdates'

import {webcrypto} from 'node:crypto'
import {http, HttpResponse} from 'msw'
import {render, screen, fireEvent, waitFor} from '@testing-library/react'
import {mswServer} from '../../mocks/mswServer'
import SearchUtils from '../components/header/cattol/search/searchUtils'

// jsdom has no SubtleCrypto; every browser serving the editor over https does
if (!globalThis.crypto?.subtle) {
  Object.defineProperty(globalThis, 'crypto', {
    value: webcrypto,
    configurable: true,
  })
}

jest.mock('../utils/tagProjectionUtils', () => ({
  checkTPEnabled: () => false,
  checkCurrentSegmentTPEnabled: () => false,
}))

const OWN_CLIENT_ID = 'tab-own-client'
// sha256('tab-own-client'), as the server sends it in `origin`
let ownOrigin

const makeSegment = (sid, overrides = {}) => ({
  jid: '7',
  id_file: '1',
  sid: String(sid),
  segment: 'Source ' + sid,
  segment_hash: 'hash' + sid,
  translation: 'Old ' + sid,
  status: 'TRANSLATED',
  warning: '0',
  source_chunk_lengths: [],
  target_chunk_lengths: {len: [0], statuses: ['TRANSLATED']},
  readonly: 'false',
  autopropagated_from: '0',
  repetitions_in_chunk: '1',
  revision_number: null,
  notes: null,
  version_number: '0',
  metadata: [],
  ...overrides,
})

const loadSegments = (segments) => {
  AppDispatcher.dispatch({
    actionType: SegmentConstants.ADD_SEGMENTS,
    segments,
    where: 'center',
  })
}

const setSegmentFlag = (sid, key, value) => {
  const index = SegmentStore.getSegmentIndex(sid)
  SegmentStore._segments = SegmentStore._segments.setIn([index, key], value)
}

const event = (overrides = {}) => ({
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
  segments: [
    {
      sid: '101',
      status: 'APPROVED',
      translation: 'New 101',
      version_number: 2,
      revision_number: 1,
      locked: false,
      warning: false,
      autopropagated_from: 0,
      target_chunk_lengths: {len: [0], statuses: ['APPROVED']},
    },
  ],
  ...overrides,
})

const segment = (sid) => SegmentStore.getSegmentByIdToJS(sid)
const notificationTitles = () =>
  CatToolActions.addNotification.mock.calls.map(([n]) => n.title)

beforeAll(async () => {
  const digest = await globalThis.crypto.subtle.digest(
    'SHA-256',
    new TextEncoder().encode(OWN_CLIENT_ID),
  )
  ownOrigin = Array.from(new Uint8Array(digest))
    .map((b) => b.toString(16).padStart(2, '0'))
    .join('')
  startSegmentSync()
})

beforeEach(async () => {
  jest.useFakeTimers()
  global.config = {
    ...global.config,
    basepath: '/',
    id_job: '7',
    first_job_segment: '100',
    password: 'translate-pw',
    currentPassword: 'translate-pw',
    revisionNumber: undefined,
    isReview: false,
    status_labels: {NEW: 'new', DRAFT: 'draft'},
  }
  resetSegmentSync()
  resetSegmentSyncState()
  await registerClientId(OWN_CLIENT_ID)
  setOwnUid(1)
  SegmentStore.removeAllSegments()
  loadSegments([makeSegment(100), makeSegment(101), makeSegment(102)])
  jest.spyOn(CatToolActions, 'addNotification').mockImplementation(() => {})
  jest
    .spyOn(CatToolActions, 'updateFooterStatistics')
    .mockImplementation(() => {})
  jest.spyOn(CatToolActions, 'reloadSegmentFilter').mockImplementation(() => {})
  jest.spyOn(CatToolActions, 'reloadQualityReport').mockImplementation(() => {})
  jest
    .spyOn(SegmentActions, 'getSegmentVersionsIssues')
    .mockImplementation(() => {})
})

afterEach(() => {
  if (jest.isMockFunction(setTimeout)) jest.runOnlyPendingTimers()
  jest.useRealTimers()
  jest.restoreAllMocks()
})

describe('isForOpenChunk', () => {
  it('matches the job and the first segment of the open chunk, as numbers', () => {
    expect(isForOpenChunk({id_job: 7, job_first_segment: 100})).toBe(true)
    expect(isForOpenChunk({id_job: 7, job_first_segment: 200})).toBe(false)
    expect(isForOpenChunk({id_job: 8, job_first_segment: 100})).toBe(false)
  })
})

describe('segments_updated', () => {
  it("shows another tab's save on a segment the user is not working on", () => {
    handleSegmentsUpdated(event())

    expect(segment('101').translation).toBe('New 101')
    expect(segment('101').savedTranslation).toBe('New 101')
    expect(segment('101').status).toBe('APPROVED')
    expect(segment('101').revision_number).toBe(1)
    expect(segment('100').translation).toBe('Old 100')
  })

  it('shows tag-like text typed in another tab as text, as a page load does', () => {
    handleSegmentsUpdated(
      event({
        segments: [{...event().segments[0], translation: 'A <g> b <g id="1">c</g>'}],
      }),
    )

    expect(segment('101').translation).toBe('A &lt;g&gt; b <g id="1">c</g>')
    expect(segment('101').savedTranslation).toBe(
      'A &lt;g&gt; b <g id="1">c</g>',
    )
  })

  it('refreshes the footer statistics once for a whole batch', () => {
    handleSegmentsUpdated(
      event({
        segments: [
          {...event().segments[0], sid: '100'},
          {...event().segments[0], sid: '101'},
        ],
      }),
    )
    jest.advanceTimersByTime(1000)

    expect(CatToolActions.updateFooterStatistics).toHaveBeenCalledTimes(1)
    expect(CatToolActions.reloadSegmentFilter).toHaveBeenCalledTimes(1)
  })

  it('ignores the events of another chunk of the same job', () => {
    handleSegmentsUpdated(event({job_first_segment: 200}))

    expect(segment('101').translation).toBe('Old 101')
  })

  it('skips segments this tab has not loaded', () => {
    handleSegmentsUpdated(
      event({segments: [{...event().segments[0], sid: '150'}]}),
    )

    expect(segment('150')).toBeNull()
    expect(CatToolActions.updateFooterStatistics).not.toHaveBeenCalled()
  })

  it('drops an event older than the last state applied to the segment', () => {
    handleSegmentsUpdated(
      event({
        as_of: '2026-12-14 10:00:02.000000',
        segments: [{...event().segments[0], translation: 'Newer'}],
      }),
    )
    handleSegmentsUpdated(
      event({
        as_of: '2026-12-14 10:00:01.000000',
        segments: [{...event().segments[0], translation: 'Older'}],
      }),
    )

    expect(segment('101').translation).toBe('Newer')
  })

  it('drops a remote event older than the save this tab just made', () => {
    // The save response's as_of, recorded by the save queue
    recordAsOf('101', '2026-12-14 10:00:05.000000')

    handleSegmentsUpdated(event({as_of: '2026-12-14 10:00:04.000000'}))

    expect(segment('101').translation).toBe('Old 101')
  })

  it('keeps an approval made at revise step 1 as APPROVED on a revise 2 page', () => {
    config.revisionNumber = REVISE_STEP_NUMBER.REVISE2

    handleSegmentsUpdated(event())

    expect(segment('101').status).toBe(SEGMENTS_STATUS.APPROVED)
  })

  it('shows an approval made at revise step 2 as APPROVED2, as a page load does', () => {
    handleSegmentsUpdated(
      event({segments: [{...event().segments[0], revision_number: 2}]}),
    )

    expect(segment('101').status).toBe(SEGMENTS_STATUS.APPROVED2)
    expect(segment('101').revision_number).toBe(2)
  })

  it('turns tag projection back on for a draft that is still without tags', () => {
    setSegmentFlag('101', 'tagged', true)
    jest
      .spyOn(SegmentStore, 'hasSegmentTagProjectionEnabled')
      .mockReturnValue(true)

    handleSegmentsUpdated(event())

    expect(segment('101').tagged).toBe(false)
  })

  it('tells the source view of a segment shown untagged to put its tags back', () => {
    setSegmentFlag('101', 'tagged', false)
    const onTagged = jest.fn()
    SegmentStore.addListener(SegmentConstants.SET_SEGMENT_TAGGED, onTagged)

    handleSegmentsUpdated(event())

    SegmentStore.removeListener(SegmentConstants.SET_SEGMENT_TAGGED, onTagged)
    expect(onTagged).toHaveBeenCalledWith('101')
    expect(segment('101').tagged).toBe(true)
  })

  it('leaves a whole segment alone when the other tab split it', () => {
    handleSegmentsUpdated(
      event({
        segments: [
          {
            ...event().segments[0],
            translation: `New A${splittedTranslationPlaceholder}New B`,
          },
        ],
      }),
    )

    expect(segment('101').translation).toBe('Old 101')
  })

  it('refreshes the statistics when its own propagation wrote only segments not loaded here', () => {
    handleSegmentsUpdated(
      event({
        origin: ownOrigin,
        action: 'propagation',
        segments: [{...event().segments[0], sid: '150'}],
      }),
    )
    jest.advanceTimersByTime(1000)

    expect(CatToolActions.updateFooterStatistics).toHaveBeenCalledTimes(1)
  })

  it('closes the conflict notice when a newer change is applied to the segment', () => {
    jest.spyOn(notificationActions, 'removeNotification')
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')
    handleSegmentsUpdated(event())
    // The user undoes the typing and stays on the segment
    setSegmentFlag('101', 'translation', segment('101').savedTranslation)

    handleSegmentsUpdated(
      event({
        as_of: '2026-12-14 10:00:05.000000',
        segments: [{...event().segments[0], translation: 'Newer 101'}],
      }),
    )

    expect(segment('101').translation).toBe('Newer 101')
    expect(notificationActions.removeNotification).toHaveBeenCalledWith({
      uid: 'remote-change-101',
    })
  })

  it("refreshes the statistics for the echo of this tab's own propagation", () => {
    // The worker propagates after the save response, which carried the statistics without it
    handleSegmentsUpdated(event({origin: ownOrigin, action: 'propagation'}))
    jest.advanceTimersByTime(1000)

    expect(segment('101').translation).toBe('New 101')
    expect(CatToolActions.updateFooterStatistics).toHaveBeenCalledTimes(1)
  })

  it("does not refresh the statistics for the echo of this tab's own save", () => {
    handleSegmentsUpdated(event({origin: ownOrigin}))
    jest.advanceTimersByTime(1000)

    expect(segment('101').translation).toBe('New 101')
    expect(CatToolActions.updateFooterStatistics).not.toHaveBeenCalled()
  })

  it('updates every part of a split segment', () => {
    SegmentStore.removeAllSegments()
    loadSegments([
      makeSegment(101, {
        segment: `First${splittedTranslationPlaceholder}Second`,
        translation: `Old A${splittedTranslationPlaceholder}Old B`,
        target_chunk_lengths: {len: [0, 5], statuses: ['DRAFT', 'DRAFT']},
      }),
    ])

    handleSegmentsUpdated(
      event({
        segments: [
          {
            ...event().segments[0],
            status: 'TRANSLATED',
            translation: `New A${splittedTranslationPlaceholder}New B`,
            target_chunk_lengths: {
              len: [0, 5],
              statuses: ['TRANSLATED', 'DRAFT'],
            },
          },
        ],
      }),
    )

    expect(segment('101-1').translation).toBe('New A')
    expect(segment('101-1').status).toBe('TRANSLATED')
    expect(segment('101-2').translation).toBe('New B')
    expect(segment('101-2').status).toBe('DRAFT')
  })

  it('updates an open segment the user has typed nothing in, without a notice', () => {
    // The search opens the segment of each result
    setSegmentFlag('101', 'opened', true)

    handleSegmentsUpdated(event())

    expect(segment('101').translation).toBe('New 101')
    expect(segment('101').opened).toBe(true)
    expect(notificationTitles()).not.toContain(
      'Conflicting edit on this segment',
    )
  })

  describe('on the segment the user has typed in', () => {
    beforeEach(() => {
      setSegmentFlag('101', 'opened', true)
      setSegmentFlag('101', 'modified', true)
      setSegmentFlag('101', 'translation', 'My unsaved text')
    })

    it('does not touch it and warns of the conflict', () => {
      handleSegmentsUpdated(event())

      expect(segment('101').translation).toBe('My unsaved text')
      expect(notificationTitles()).toContain('Conflicting edit on this segment')
    })

    it('applies the held-back state once the user leaves the segment without the edit', () => {
      handleSegmentsUpdated(event())
      // The user undoes the typing and leaves
      setSegmentFlag('101', 'translation', segment('101').savedTranslation)

      AppDispatcher.dispatch({actionType: SegmentConstants.CLOSE_SEGMENT})
      jest.runOnlyPendingTimers()

      expect(segment('101').translation).toBe('New 101')
    })

    it('discards the held-back state when the user saved after it', () => {
      handleSegmentsUpdated(event())
      // The user's own save committed later
      recordAsOf('101', '2026-12-14 10:00:09.000000')

      setSegmentFlag('101', 'opened', false)
      flushPending()

      expect(segment('101').translation).toBe('My unsaved text')
    })

    it('keeps the saved text when an older remote state was held back during the save', () => {
      // Another tab's state, read just before this tab's save committed
      handleSegmentsUpdated(event({as_of: '2026-12-14 10:00:01.000000'}))
      // The echo of this tab's own save, read after its commit
      handleSegmentsUpdated(
        event({
          origin: ownOrigin,
          as_of: '2026-12-14 10:00:02.000000',
          segments: [{...event().segments[0], translation: 'Mine'}],
        }),
      )

      setSegmentFlag('101', 'opened', false)
      flushPending()

      expect(segment('101').translation).toBe('My unsaved text')
    })

    describe("the conflict notice's button", () => {
      const serverHolds = (translation, asOf) =>
        mswServer.use(
          http.post('/api/app/get-segments', () =>
            HttpResponse.json({
              errors: [],
              data: {
                where: 'center',
                as_of: asOf,
                files: {
                  1: {
                    segments: [
                      makeSegment(101, {translation, status: 'APPROVED'}),
                    ],
                  },
                },
              },
            }),
          ),
        )
      const conflictNotice = () =>
        CatToolActions.addNotification.mock.calls
          .map(([n]) => n)
          .find((n) => n.title === 'Conflicting edit on this segment')

      beforeEach(() => {
        jest.useRealTimers()
        // The user has typed in the open segment
        setSegmentFlag('101', 'modified', true)
        setSegmentFlag('101', 'translation', 'My unsaved text')
      })

      it('can be reached with the keyboard', () => {
        handleSegmentsUpdated(event())

        render(<p>{conflictNotice().text}</p>)

        expect(
          screen.getByRole('button', {name: 'Load new version'}),
        ).toHaveAttribute('tabindex', '0')
      })

      it('keeps what the user typed after clicking, while the version was loading', async () => {
        mswServer.use(
          http.post('/api/app/get-segments', () => {
            // The user types again while the request is on its way
            setSegmentFlag('101', 'translation', 'Typed after the click')
            return HttpResponse.json({
              errors: [],
              data: {
                where: 'center',
                files: {
                  1: {
                    segments: [
                      makeSegment(101, {translation: 'Server version'}),
                    ],
                  },
                },
              },
            })
          }),
        )
        handleSegmentsUpdated(event())

        const loaded = await loadLatestVersion('101')

        expect(loaded).toBe(false)
        expect(segment('101').translation).toBe('Typed after the click')
        expect(notificationTitles()).not.toContain(
          "Couldn't load the new version",
        )
      })

      it('replaces the open segment with what the server holds now', async () => {
        serverHolds('Server version')
        handleSegmentsUpdated(event())

        render(<p>{conflictNotice().text}</p>)
        fireEvent.click(screen.getByRole('button', {name: 'Load new version'}))

        await waitFor(() =>
          expect(segment('101').translation).toBe('Server version'),
        )
        expect(segment('101').opened).toBe(true)
        expect(segment('101').modified).toBe(false)
        expect(segment('101').status).toBe('APPROVED')
      })

      it('skips a live update read before the version it loaded', async () => {
        serverHolds('Server version', '2026-12-14 10:00:07.000000')
        handleSegmentsUpdated(event())

        await loadLatestVersion('101')
        handleSegmentsUpdated(
          event({
            as_of: '2026-12-14 10:00:06.000000',
            segments: [{...event().segments[0], translation: 'Older'}],
          }),
        )
        flushPending()

        expect(segment('101').translation).toBe('Server version')
      })

      it('lets the held state go and closes the notice once loaded', async () => {
        jest.spyOn(notificationActions, 'removeNotification')
        serverHolds('Server version')
        handleSegmentsUpdated(event())

        render(<p>{conflictNotice().text}</p>)
        fireEvent.click(screen.getByRole('button', {name: 'Load new version'}))
        await waitFor(() =>
          expect(segment('101').translation).toBe('Server version'),
        )

        expect(notificationActions.removeNotification).toHaveBeenCalledWith({
          uid: 'remote-change-101',
        })
        // Leaving the segment must not apply the held event over what was loaded
        setSegmentFlag('101', 'opened', false)
        flushPending()
        expect(segment('101').translation).toBe('Server version')
      })

      it("waits for the user's save to finish before reading the segment", async () => {
        let saving = true
        jest
          .spyOn(setTranslationUtil, 'isSegmentSavePending')
          .mockImplementation(() => saving)
        const read = jest.fn()
        mswServer.use(
          http.post('/api/app/get-segments', () => {
            read()
            return HttpResponse.json({
              errors: [],
              data: {
                files: {
                  1: {
                    segments: [makeSegment(101, {translation: 'After save'})],
                  },
                },
              },
            })
          }),
        )
        handleSegmentsUpdated(event())

        const loaded = loadLatestVersion('101')
        await new Promise((resolve) => setTimeout(resolve, 250))
        expect(read).not.toHaveBeenCalled()

        saving = false
        await expect(loaded).resolves.toBe(true)
        expect(read).toHaveBeenCalledTimes(1)
        expect(segment('101').translation).toBe('After save')
      })

      it('keeps a newer change that arrived while loading, with its notice', async () => {
        jest.spyOn(notificationActions, 'removeNotification')
        mswServer.use(
          http.post('/api/app/get-segments', () => {
            // Another write comes in while the read is on its way
            handleSegmentsUpdated(
              event({
                as_of: '2026-12-14 10:00:07.000000',
                segments: [{...event().segments[0], translation: 'Newest'}],
              }),
            )
            return HttpResponse.json({
              errors: [],
              data: {
                files: {
                  1: {
                    segments: [
                      makeSegment(101, {translation: 'Read before it'}),
                    ],
                  },
                },
              },
            })
          }),
        )
        handleSegmentsUpdated(event())

        await loadLatestVersion('101')

        expect(notificationActions.removeNotification).not.toHaveBeenCalled()
        setSegmentFlag('101', 'opened', false)
        flushPending()
        expect(segment('101').translation).toBe('Newest')
      })

      it('says so when the new version cannot be loaded', async () => {
        mswServer.use(
          http.post('/api/app/get-segments', () =>
            HttpResponse.json({errors: [], data: {files: {}}}),
          ),
        )
        handleSegmentsUpdated(event())

        render(<p>{conflictNotice().text}</p>)
        fireEvent.click(screen.getByRole('button', {name: 'Load new version'}))

        await waitFor(() =>
          expect(notificationTitles()).toContain(
            "Couldn't load the new version",
          ),
        )
        expect(segment('101').translation).toBe('My unsaved text')
      })

      it("names the other tab when the change was the same user's", () => {
        handleSegmentsUpdated(event({actor: {uid: 1, full_name: 'Me'}}))

        render(<p>{conflictNotice().text}</p>)

        expect(screen.getByText(/changed in another tab/)).toBeInTheDocument()
        expect(
          screen.getByRole('button', {name: 'Load new version'}),
        ).toBeInTheDocument()
      })
    })

    it("raises no conflict for the echo of this tab's own save", () => {
      handleSegmentsUpdated(event({origin: ownOrigin}))

      expect(notificationTitles()).not.toContain(
        'Conflicting edit on this segment',
      )
    })
  })

  it('tells the user once that someone else is working on the link', () => {
    handleSegmentsUpdated(event({as_of: '2026-12-14 10:00:01.000000'}))
    handleSegmentsUpdated(event({as_of: '2026-12-14 10:00:02.000000'}))

    expect(
      notificationTitles().filter((t) => t === 'Co-editing in progress'),
    ).toHaveLength(1)
  })

  it('does not announce co-editing for the same user in another tab, nor for TM analysis', () => {
    handleSegmentsUpdated(event({actor: {uid: 1, full_name: 'Me'}}))
    handleSegmentsUpdated(
      event({
        actor: null,
        action: 'tm_analysis',
        as_of: '2026-12-14 10:00:03.000000',
      }),
    )

    expect(notificationTitles()).not.toContain('Co-editing in progress')
  })
})

describe('loading the new version while a save never finishes', () => {
  it('shows the error instead of loading, so the save cannot commit over it', async () => {
    jest.spyOn(setTranslationUtil, 'isSegmentSavePending').mockReturnValue(true)
    // Had the load gone ahead, this is what the segment would show
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        HttpResponse.json({
          errors: [],
          data: {
            files: {
              1: {
                segments: [makeSegment(101, {translation: 'Server version'})],
              },
            },
          },
        }),
      ),
    )
    setSegmentFlag('101', 'opened', true)
    handleSegmentsUpdated(event())

    const loaded = loadLatestVersion('101')
    await jest.advanceTimersByTimeAsync(10000)

    await expect(loaded).resolves.toBe(false)
    expect(notificationTitles()).toContain("Couldn't load the new version")
    expect(segment('101').translation).toBe('Old 101')
  })
})

describe('segment_issues_updated', () => {
  const issuesEvent = (overrides = {}) => ({
    _type: 'segment_issues_updated',
    action: 'deleted_by_status',
    id_job: 7,
    job_first_segment: 100,
    origin: 'someone-elses-hash',
    id_segment: '101',
    id_issue: 5,
    ...overrides,
  })

  beforeEach(() => {
    config.isReview = true
  })

  it('refreshes the issues of the segment once for a burst of messages', () => {
    handleSegmentIssuesUpdated(issuesEvent({id_issue: 5}))
    handleSegmentIssuesUpdated(issuesEvent({id_issue: 6}))
    jest.advanceTimersByTime(500)

    expect(SegmentActions.getSegmentVersionsIssues).toHaveBeenCalledTimes(1)
    expect(SegmentActions.getSegmentVersionsIssues).toHaveBeenCalledWith('101')
    expect(CatToolActions.reloadQualityReport).toHaveBeenCalledTimes(1)
  })

  it('reloads the quality report once for a burst on several segments', () => {
    // A bulk approve deletes the issues of every segment it changes, one message each
    handleSegmentIssuesUpdated(issuesEvent({id_segment: '100'}))
    handleSegmentIssuesUpdated(issuesEvent({id_segment: '101'}))
    jest.advanceTimersByTime(500)

    expect(SegmentActions.getSegmentVersionsIssues).toHaveBeenCalledTimes(2)
    expect(CatToolActions.reloadQualityReport).toHaveBeenCalledTimes(1)
  })

  it('fetches nothing on a translate page, which shows no issues', () => {
    config.isReview = false

    handleSegmentIssuesUpdated(issuesEvent())
    jest.advanceTimersByTime(500)

    expect(SegmentActions.getSegmentVersionsIssues).not.toHaveBeenCalled()
    expect(CatToolActions.reloadQualityReport).not.toHaveBeenCalled()
  })

  it("ignores the echo of this tab's own issue change", () => {
    handleSegmentIssuesUpdated(issuesEvent({origin: ownOrigin}))
    jest.advanceTimersByTime(500)

    expect(SegmentActions.getSegmentVersionsIssues).not.toHaveBeenCalled()
  })
})

describe('search panel', () => {
  afterEach(() => {
    SearchUtils.searchOpen = false
  })

  it('warns that open search results are out of date after a remote replace all', () => {
    SearchUtils.searchOpen = true

    handleSegmentsUpdated(event({action: 'replace_all'}))

    expect(notificationTitles()).toContain('Search results may be out of date')
  })

  it('says nothing when the search panel is closed', () => {
    handleSegmentsUpdated(event({action: 'replace_all'}))

    expect(notificationTitles()).not.toContain(
      'Search results may be out of date',
    )
  })
})

describe('resync after a reconnect', () => {
  beforeEach(() => {
    jest.useRealTimers()
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        // GetSegmentsController puts the files under `data`
        HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {
                segments: [
                  makeSegment(100, {translation: 'Changed while offline'}),
                  makeSegment(101, {translation: 'Also changed'}),
                ],
              },
            },
          },
        }),
      ),
    )
  })

  it('reads the loaded segments again and leaves the one being edited alone', async () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    await resyncLoadedSegments()

    expect(segment('100').translation).toBe('Changed while offline')
    expect(segment('101').translation).toBe('My unsaved text')
  })

  it('does not put back an older text over a live update that came in during the read', async () => {
    mswServer.use(
      http.post('/api/app/get-segments', () => {
        // Read by the server before this live update was written
        handleSegmentsUpdated(
          event({
            segments: [
              {...event().segments[0], sid: '100', translation: 'Live update'},
            ],
          }),
        )
        return HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {segments: [makeSegment(100, {translation: 'Older read'})]},
            },
          },
        })
      }),
    )

    await resyncLoadedSegments()

    expect(segment('100').translation).toBe('Live update')
  })

  it('sees no conflict in tag-like text the user saved before the connection dropped', async () => {
    setSegmentFlag('100', 'opened', true)
    setSegmentFlag('100', 'modified', true)
    setSegmentFlag('100', 'savedTranslation', 'A &lt;g&gt; b')
    setSegmentFlag('100', 'translation', 'A &lt;g&gt; b, still typing')
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {segments: [makeSegment(100, {translation: 'A <g> b'})]},
            },
          },
        }),
      ),
    )

    await resyncLoadedSegments()

    expect(notificationTitles()).toEqual([])
    expect(segment('100').translation).toBe('A &lt;g&gt; b, still typing')
  })

  it('applies the newer of two reconnect reads that overlap', async () => {
    let calls = 0
    mswServer.use(
      http.post('/api/app/get-segments', async () => {
        calls += 1
        const call = calls
        // The second read is the slower one, so the first lands first
        if (call === 2) await new Promise((resolve) => setTimeout(resolve, 50))
        return HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {
                segments: [
                  makeSegment(100, {
                    translation: call === 1 ? 'First read' : 'Second read',
                  }),
                ],
              },
            },
          },
        })
      }),
    )

    // The socket drops and comes back twice in a row
    const first = resyncLoadedSegments()
    const second = resyncLoadedSegments()
    await Promise.all([first, second])

    await waitFor(() => expect(segment('100').translation).toBe('Second read'))
    expect(calls).toBe(2)
  })

  it('refreshes the issues and the quality report on a revise page', async () => {
    config.isReview = true

    await resyncLoadedSegments()

    await waitFor(() =>
      expect(CatToolActions.reloadQualityReport).toHaveBeenCalledTimes(1),
    )
  })

  it('keeps a change held back during the read, newer than the one held before it', async () => {
    jest.spyOn(notificationActions, 'removeNotification')
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')
    handleSegmentsUpdated(event())
    mswServer.use(
      http.post('/api/app/get-segments', () => {
        // Someone changes it again while the read is on its way...
        handleSegmentsUpdated(
          event({
            as_of: '2026-12-14 10:00:05.000000',
            segments: [{...event().segments[0], translation: 'Newer 101'}],
          }),
        )
        // ...and the user undoes the typing before the read comes back
        setSegmentFlag('101', 'translation', segment('101').savedTranslation)
        return HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {1: {segments: [makeSegment(101, {translation: 'Read'})]}},
          },
        })
      }),
    )

    await resyncLoadedSegments()

    expect(notificationActions.removeNotification).not.toHaveBeenCalledWith({
      uid: 'remote-change-101',
    })
  })

  it('closes the conflict notice of a segment it brings up to date', async () => {
    jest.spyOn(notificationActions, 'removeNotification')
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')
    handleSegmentsUpdated(event())
    // The user undoes the typing, without leaving the segment
    setSegmentFlag('101', 'translation', segment('101').savedTranslation)

    await resyncLoadedSegments()

    expect(segment('101').translation).toBe('Also changed')
    expect(notificationActions.removeNotification).toHaveBeenCalledWith({
      uid: 'remote-change-101',
    })
  })

  it('warns about the segment being edited when it changed while the socket was down', async () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    await resyncLoadedSegments()

    const notice = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .find((n) => n.title === 'Conflicting edit on this segment')
    render(<p>{notice.text}</p>)
    expect(
      screen.getByText(/was changed while you were offline/),
    ).toBeInTheDocument()
  })

  const answerWithAsOf = (asOf) =>
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            as_of: asOf,
            files: {
              1: {
                segments: [
                  makeSegment(100, {translation: 'Changed while offline'}),
                  makeSegment(101, {translation: 'Also changed'}),
                ],
              },
            },
          },
        }),
      ),
    )

  it('skips a live update read before it, by the as_of of the read', async () => {
    answerWithAsOf('2026-12-14 10:00:05.000000')

    await resyncLoadedSegments()
    handleSegmentsUpdated(
      event({
        as_of: '2026-12-14 10:00:01.000000',
        segments: [{...event().segments[0], sid: '100', translation: 'Older'}],
      }),
    )

    expect(segment('100').translation).toBe('Changed while offline')
  })

  it('holds the read back for the segment being edited, and applies it once the user leaves', async () => {
    answerWithAsOf('2026-12-14 10:00:05.000000')
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    await resyncLoadedSegments()
    expect(segment('101').translation).toBe('My unsaved text')
    // The user undoes the typing and leaves the segment
    setSegmentFlag('101', 'translation', segment('101').savedTranslation)
    setSegmentFlag('101', 'opened', false)
    flushPending()

    expect(segment('101').translation).toBe('Also changed')
  })

  it('raises no conflict for the segment being edited when the server still holds its saved text', async () => {
    setSegmentFlag('100', 'opened', true)
    setSegmentFlag('100', 'modified', true)
    setSegmentFlag('100', 'translation', 'My unsaved text')
    setSegmentFlag('100', 'savedTranslation', 'Changed while offline')

    await resyncLoadedSegments()

    expect(notificationTitles()).not.toContain(
      'Conflicting edit on this segment',
    )
  })
})

describe('a segment split or merged in another tab', () => {
  const splitSource = ['Source 101 a', 'Source 101 b'].join(
    splittedTranslationPlaceholder,
  )
  const splitTranslation = ['Part one', 'Part two'].join(
    splittedTranslationPlaceholder,
  )
  const splitEvent = () =>
    event({
      segments: [
        {
          ...event().segments[0],
          translation: splitTranslation,
          target_chunk_lengths: {
            len: [0, 12],
            statuses: ['TRANSLATED', 'TRANSLATED'],
          },
        },
      ],
    })

  beforeEach(() => {
    jest.useRealTimers()
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {
                segments: [
                  makeSegment(101, {
                    segment: splitSource,
                    translation: splitTranslation,
                    target_chunk_lengths: {
                      len: [0, 12],
                      statuses: ['TRANSLATED', 'TRANSLATED'],
                    },
                  }),
                ],
              },
            },
          },
        }),
      ),
    )
  })

  it('skips a live update read before its read of the segment', async () => {
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            as_of: '2026-12-14 10:00:09.000000',
            files: {
              1: {
                segments: [
                  makeSegment(101, {
                    segment: splitSource,
                    translation: splitTranslation,
                    target_chunk_lengths: {
                      len: [0, 12],
                      statuses: ['TRANSLATED', 'TRANSLATED'],
                    },
                  }),
                ],
              },
            },
          },
        }),
      ),
    )
    handleSegmentsUpdated(splitEvent())
    await waitFor(() =>
      expect(SegmentStore.getSegmentsSplitGroup('101')).toHaveLength(2),
    )

    handleSegmentsUpdated(
      event({
        as_of: '2026-12-14 10:00:05.000000',
        segments: [
          {
            ...splitEvent().segments[0],
            translation: ['Stale one', 'Stale two'].join(
              splittedTranslationPlaceholder,
            ),
          },
        ],
      }),
    )

    expect(
      SegmentStore.getSegmentsSplitGroup('101').map((part) => part.translation),
    ).toEqual(['Part one', 'Part two'])
  })

  it('reads the segment again when a second split arrives during the first read', async () => {
    const threeParts = ['One', 'Two', 'Three'].join(
      splittedTranslationPlaceholder,
    )
    const threePartSegment = makeSegment(101, {
      segment: ['S a', 'S b', 'S c'].join(splittedTranslationPlaceholder),
      translation: threeParts,
      target_chunk_lengths: {
        len: [0, 3, 6],
        statuses: ['TRANSLATED', 'TRANSLATED', 'TRANSLATED'],
      },
    })
    let calls = 0
    mswServer.use(
      http.post('/api/app/get-segments', () => {
        calls += 1
        if (calls === 1) {
          // Split again in the other tab while this read is on its way
          handleSegmentsUpdated(
            event({
              as_of: '2026-12-14 10:00:05.000000',
              segments: [{...event().segments[0], translation: threeParts}],
            }),
          )
        }
        const segment =
          calls === 1
            ? makeSegment(101, {
                segment: splitSource,
                translation: splitTranslation,
                target_chunk_lengths: {
                  len: [0, 12],
                  statuses: ['TRANSLATED', 'TRANSLATED'],
                },
              })
            : threePartSegment
        return HttpResponse.json({
          errors: [],
          data: {where: 'center', files: {1: {segments: [segment]}}},
        })
      }),
    )

    handleSegmentsUpdated(splitEvent())

    await waitFor(() => expect(segment('101-3')?.translation).toBe('Three'))
    expect(calls).toBe(2)
  })

  it('reads the segment again when it is split while "Load new version" is reading it', async () => {
    let calls = 0
    mswServer.use(
      http.post('/api/app/get-segments', () => {
        calls += 1
        if (calls === 1) handleSegmentsUpdated(splitEvent())
        const segment =
          calls === 1
            ? makeSegment(101, {translation: 'Server version'})
            : makeSegment(101, {
                segment: splitSource,
                translation: splitTranslation,
                target_chunk_lengths: {
                  len: [0, 12],
                  statuses: ['TRANSLATED', 'TRANSLATED'],
                },
              })
        return HttpResponse.json({
          errors: [],
          data: {where: 'center', files: {1: {segments: [segment]}}},
        })
      }),
    )

    await loadLatestVersion('101')

    await waitFor(() => expect(segment('101-2')?.translation).toBe('Part two'))
    expect(calls).toBe(2)
  })

  it('keeps a newer change held back while it was reading, with its notice', async () => {
    jest.spyOn(notificationActions, 'removeNotification')
    let calls = 0
    mswServer.use(
      http.post('/api/app/get-segments', () => {
        calls += 1
        // Meanwhile the user types in the segment and someone else changes it again
        if (calls === 1) {
          setSegmentFlag('101', 'modified', true)
          setSegmentFlag('101', 'translation', 'My unsaved text')
          handleSegmentsUpdated(
            event({
              as_of: '2026-12-14 10:00:05.000000',
              segments: [{...event().segments[0], translation: 'Newer 101'}],
            }),
          )
          // ...then undoes the typing before the read comes back
          setSegmentFlag('101', 'translation', segment('101').savedTranslation)
        }
        return HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {
                segments: [
                  makeSegment(101, {
                    segment: splitSource,
                    translation: splitTranslation,
                    target_chunk_lengths: {
                      len: [0, 12],
                      statuses: ['TRANSLATED', 'TRANSLATED'],
                    },
                  }),
                ],
              },
            },
          },
        })
      }),
    )

    handleSegmentsUpdated(splitEvent())

    await waitFor(() => expect(segment('101-1')?.translation).toBe('Part one'))
    expect(notificationActions.removeNotification).not.toHaveBeenCalledWith({
      uid: 'remote-change-101',
    })
  })

  it('drops the old segment from the bulk selection', async () => {
    SegmentStore.segmentsInBulk = ['101', '100']

    handleSegmentsUpdated(splitEvent())

    await waitFor(() => expect(segment('101-1')?.translation).toBe('Part one'))
    expect(SegmentStore.segmentsInBulk).toEqual(['100'])
  })

  it('shows the new parts in place of the old segment', async () => {
    handleSegmentsUpdated(splitEvent())

    await waitFor(() => expect(segment('101-1')?.translation).toBe('Part one'))
    expect(segment('101-2').translation).toBe('Part two')
    // The whole row is gone: the split marker never reaches an editor
    const sids = SegmentStore._segments.map((row) => row.get('sid')).toArray()
    expect(sids).not.toContain('101')
    expect(sids.filter((sid) => sid.startsWith('101'))).toEqual([
      '101-1',
      '101-2',
    ])
  })

  it("loads the new parts from the conflict notice's button", async () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')
    handleSegmentsUpdated(splitEvent())
    expect(segment('101').translation).toBe('My unsaved text')

    const notice = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .find((n) => n.title === 'Conflicting edit on this segment')
    render(<p>{notice.text}</p>)
    fireEvent.click(screen.getByRole('button', {name: 'Load new version'}))

    await waitFor(() => expect(segment('101-1')?.translation).toBe('Part one'))
    expect(notificationTitles()).not.toContain("Couldn't load the new version")
  })
})

describe('a page served over plain http', () => {
  it("still recognises this tab's own echo, with no SubtleCrypto", async () => {
    const {crypto} = globalThis
    Object.defineProperty(globalThis, 'crypto', {value: {}, configurable: true})
    resetSegmentSyncState()
    await registerClientId(OWN_CLIENT_ID)
    Object.defineProperty(globalThis, 'crypto', {
      value: crypto,
      configurable: true,
    })
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    handleSegmentsUpdated(event({origin: ownOrigin}))

    expect(notificationTitles()).not.toContain(
      'Conflicting edit on this segment',
    )
  })
})

describe('the conflict notice for a TM pre-translation', () => {
  it('says the segment was pre-translated', () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    handleSegmentsUpdated(event({actor: null, action: 'tm_analysis'}))

    const notice = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .find((n) => n.title === 'Conflicting edit on this segment')
    render(<p>{notice.text}</p>)
    expect(screen.getByText(/has just been pre-translated/)).toBeInTheDocument()
    expect(screen.queryByText(/Someone else/)).not.toBeInTheDocument()
  })
})

describe('a conflicting change by another user', () => {
  it('names that user in the conflict notice', () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    handleSegmentsUpdated(event({actor: {uid: 99, full_name: 'Laura Conti'}}))

    const notice = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .find((n) => n.title === 'Conflicting edit on this segment')
    render(<p>{notice.text}</p>)
    expect(
      screen.getByText(/Laura Conti has just changed the segment/),
    ).toBeInTheDocument()
    expect(screen.queryByText(/Someone else/)).not.toBeInTheDocument()
  })
})

describe('a change by a user who is not logged in', () => {
  it('is worded as someone else, and announces co-editing', () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    handleSegmentsUpdated(event({actor: null}))

    const notice = CatToolActions.addNotification.mock.calls
      .map(([n]) => n)
      .find((n) => n.title === 'Conflicting edit on this segment')
    render(<p>{notice.text}</p>)
    expect(
      screen.getByText(/Someone else has just changed/),
    ).toBeInTheDocument()
    expect(notificationTitles()).toContain('Co-editing in progress')
  })
})

describe('an issue changed by someone else', () => {
  beforeEach(() => {
    config.isReview = true
  })

  it('tells and marks nothing on a translate page, which does not show issues', () => {
    config.isReview = false
    handleSegmentIssuesUpdated({
      _type: 'segment_issues_updated',
      action: 'add',
      id_job: 7,
      job_first_segment: 100,
      origin: 'someone-elses-hash',
      actor: {uid: 2, full_name: 'Reviser'},
      id_segment: '101',
      id_issue: 5,
    })

    expect(notificationTitles()).not.toContain('Co-editing in progress')
    expect(getRemoteUpdate('101')).toBeUndefined()
  })

  it('tells the user once that someone else is working on the link', () => {
    const issueEvent = {
      _type: 'segment_issues_updated',
      action: 'add',
      id_job: 7,
      job_first_segment: 100,
      job_last_segment: 199,
      id_segment: '101',
      origin: 'someone-elses-hash',
      actor: {uid: 2, full_name: 'Other reviewer'},
      as_of: '2026-12-14 10:00:00.000001',
    }

    handleSegmentIssuesUpdated(issueEvent)
    handleSegmentIssuesUpdated({...issueEvent, action: 'comment'})

    expect(
      notificationTitles().filter((t) => t === 'Co-editing in progress'),
    ).toHaveLength(1)
  })
})

describe('waiting for a bulk status change this tab sent', () => {
  const completion = (overrides = {}) => ({
    _type: 'bulk_action_completed',
    action: 'bulk_status_change',
    id_job: 7,
    job_first_segment: 100,
    job_last_segment: 199,
    origin: ownOrigin,
    segment_ids: [100, 101],
    status: 'APPROVED',
    ...overrides,
  })

  beforeEach(() => setSocketReady(true))

  it('ends once every request has completed', async () => {
    const done = expectOwnBulkCompletions(2)

    handleBulkActionCompleted(completion())
    handleBulkActionCompleted(completion({segment_ids: []}))

    await expect(done).resolves.toBe(true)
  })

  it("counts only this tab's own completions, on its own chunk", async () => {
    const done = expectOwnBulkCompletions(1)

    handleBulkActionCompleted(completion({origin: 'someone-elses-hash'}))
    handleBulkActionCompleted(completion({job_first_segment: 200}))
    handleBulkActionCompleted(completion({action: 'copy_source_to_target'}))
    jest.advanceTimersByTime(30000)

    await expect(done).resolves.toBe(false)
  })

  it('gives up at once when the socket is not connected', async () => {
    setSocketReady(false)

    await expect(expectOwnBulkCompletions(1)).resolves.toBe(false)
  })

  it('gives up when the socket drops while waiting', async () => {
    const done = expectOwnBulkCompletions(1)

    setSocketReady(false)

    await expect(done).resolves.toBe(false)
  })

  it('gives up when the completion is late', async () => {
    const done = expectOwnBulkCompletions(1)

    jest.advanceTimersByTime(30000)

    await expect(done).resolves.toBe(false)
  })

  it('settles the bulk that sent the request, not the oldest one in flight', async () => {
    let firstDone = null
    const first = expectOwnBulkCompletions(1)
    first.then((value) => {
      firstDone = value
    })
    newBulkRequestId(first.waiter)
    const second = expectOwnBulkCompletions(1)
    const secondRequest = newBulkRequestId(second.waiter)

    handleBulkActionCompleted(completion({request_id: secondRequest}))

    await expect(second).resolves.toBe(true)
    expect(firstDone).toBeNull()
  })

  it('counts a request id it no longer waits for for no bulk', async () => {
    let done = null
    expectOwnBulkCompletions(1).then((value) => {
      done = value
    })

    handleBulkActionCompleted(completion({request_id: 'timed-out-request'}))
    await Promise.resolve()

    expect(done).toBeNull()
  })

  it('counts a completion without a request id, from an older server, for the oldest bulk', async () => {
    const first = expectOwnBulkCompletions(1)
    newBulkRequestId(first.waiter)

    handleBulkActionCompleted(completion({request_id: null}))

    await expect(first).resolves.toBe(true)
  })

  it('counts each request id once', async () => {
    let done = null
    const bulk = expectOwnBulkCompletions(2)
    bulk.then((value) => {
      done = value
    })
    const requestId = newBulkRequestId(bulk.waiter)

    handleBulkActionCompleted(completion({request_id: requestId}))
    handleBulkActionCompleted(completion({request_id: requestId}))
    await Promise.resolve()

    expect(done).toBeNull()
  })
})

describe('remote update marks', () => {
  const mark = (sid) => getRemoteUpdate(sid)?.change

  it('marks a closed segment changed by another user, with what changed', () => {
    handleSegmentsUpdated(event())

    expect(mark('101')).toEqual(
      expect.objectContaining({
        by: 'user',
        name: 'Other translator',
        action: 'set_translation',
        status: {from: 'TRANSLATED', to: 'APPROVED'},
        translationChanged: true,
      }),
    )
    expect(mark('100')).toBeUndefined()
  })

  it('tells the user apart in another tab, and a writer with no name', () => {
    handleSegmentsUpdated(
      event({actor: {uid: 1, full_name: 'Me'}, action: 'propagation'}),
    )
    handleSegmentsUpdated(
      event({
        actor: null,
        action: 'replace_all',
        as_of: '2026-12-14 10:00:00.000002',
        segments: [{...event().segments[0], sid: '100'}],
      }),
    )

    expect(mark('101')).toEqual(
      expect.objectContaining({by: 'self', action: 'propagation'}),
    )
    expect(mark('100')).toEqual(
      expect.objectContaining({by: 'other', action: 'replace_all'}),
    )
  })

  it('counts the changes made before the last one', () => {
    handleSegmentsUpdated(event())
    handleSegmentsUpdated(
      event({
        as_of: '2026-12-14 10:00:00.000002',
        segments: [{...event().segments[0], translation: 'Newer 101'}],
      }),
    )

    expect(getRemoteUpdate('101').earlier).toBe(1)
    // The status was already the new one before the second change
    expect(mark('101')).toEqual(
      expect.objectContaining({status: null, translationChanged: true}),
    )
  })

  it.each(['tm_analysis', 'bulk_status_change'])(
    'does not mark the segments a %s writes',
    (action) => {
      handleSegmentsUpdated(event({action}))

      expect(segment('101').translation).toBe('New 101')
      expect(mark('101')).toBeUndefined()
    },
  )

  it("does not mark the echo of this tab's own write", () => {
    handleSegmentsUpdated(event({origin: ownOrigin}))

    expect(mark('101')).toBeUndefined()
  })

  it('does not mark a write that changes nothing shown', () => {
    handleSegmentsUpdated(
      event({
        segments: [
          {
            ...event().segments[0],
            status: 'TRANSLATED',
            translation: 'Old 101',
          },
        ],
      }),
    )

    expect(mark('101')).toBeUndefined()
  })

  it('does not mark the open segment, where the change is in view', () => {
    setSegmentFlag('101', 'opened', true)

    handleSegmentsUpdated(event())

    expect(segment('101').translation).toBe('New 101')
    expect(mark('101')).toBeUndefined()
  })

  it('does not mark a change held back as a conflict, nor when it is applied on leaving', () => {
    setSegmentFlag('101', 'opened', true)
    setSegmentFlag('101', 'modified', true)
    setSegmentFlag('101', 'translation', 'My unsaved text')

    handleSegmentsUpdated(event())
    expect(mark('101')).toBeUndefined()

    setSegmentFlag('101', 'translation', segment('101').savedTranslation)
    setSegmentFlag('101', 'opened', false)
    flushPending()

    expect(segment('101').translation).toBe('New 101')
    expect(mark('101')).toBeUndefined()
  })

  it('marks the segments a reconnect read finds changed', async () => {
    jest.useRealTimers()
    mswServer.use(
      http.post('/api/app/get-segments', () =>
        HttpResponse.json({
          errors: [],
          data: {
            where: 'center',
            files: {
              1: {
                segments: [
                  makeSegment(100, {status: 'APPROVED'}),
                  makeSegment(101),
                ],
              },
            },
          },
        }),
      ),
    )

    await resyncLoadedSegments()

    expect(mark('100')).toEqual(
      expect.objectContaining({
        by: 'offline',
        status: {from: 'TRANSLATED', to: 'APPROVED'},
        translationChanged: false,
      }),
    )
    expect(mark('101')).toBeUndefined()
  })

  describe('from segment_issues_updated', () => {
    const issuesEvent = (overrides = {}) => ({
      _type: 'segment_issues_updated',
      action: 'add',
      id_job: 7,
      job_first_segment: 100,
      origin: 'someone-elses-hash',
      actor: {uid: 2, full_name: 'Reviser'},
      id_segment: '101',
      id_issue: 5,
      issue: {id_category: 3, severity: 'Minor'},
      ...overrides,
    })

    beforeEach(() => {
      config.isReview = true
      config.lqa_flat_categories = [{id: '3', label: 'Style'}]
    })

    it('marks an issue added, with its category and severity', () => {
      handleSegmentIssuesUpdated(issuesEvent())

      expect(mark('101')).toEqual(
        expect.objectContaining({
          by: 'user',
          name: 'Reviser',
          notes: ['Issue added: Style, Minor'],
        }),
      )
    })

    it('marks an issue added without details, and an issue deleted', () => {
      handleSegmentIssuesUpdated(issuesEvent({issue: null}))
      expect(mark('101').notes).toEqual(['Issue added'])

      handleSegmentIssuesUpdated(
        issuesEvent({action: 'delete', id_segment: '100'}),
      )
      expect(mark('100').notes).toEqual(['Issue deleted'])
    })

    it.each([
      ['an update', {action: 'update'}],
      ['a deletion by a status change', {action: 'deleted_by_status'}],
      ['the echo of this tab', {origin: 'OWN'}],
      ['a write with no actor', {actor: null}],
      ['an open segment', {}, true],
    ])('does not mark %s', (_, overrides, opened = false) => {
      if (opened) setSegmentFlag('101', 'opened', true)
      const origin = overrides.origin === 'OWN' ? {origin: ownOrigin} : {}

      handleSegmentIssuesUpdated(issuesEvent({...overrides, ...origin}))

      expect(mark('101')).toBeUndefined()
    })
  })

  describe('from comment messages', () => {
    const comment = (overrides = {}) => ({
      id: 9,
      id_segment: 101,
      uid: 2,
      full_name: 'Ann Smith',
      is_anonymous: 0,
      message_type: 1,
      message: 'Please check this',
      ...overrides,
    })

    it('marks a comment added by another user, quoting its first line', () => {
      handleCommentFromSocket(
        comment({
          message:
            '{@3@} the term in this sentence is not the one in the glossary, please fix it\nThanks',
        }),
      )

      expect(mark('101')).toEqual(
        expect.objectContaining({
          by: 'user',
          name: 'Ann Smith',
          action: 'comment',
        }),
      )
      expect(mark('101').notes).toEqual([
        'Comment added: “the term in this sentence is not the one in the glossary, p…”',
      ])
    })

    it('marks a short comment whole, and one with no text', () => {
      handleCommentFromSocket(comment())
      expect(mark('101').notes).toEqual(['Comment added: “Please check this”'])

      handleCommentFromSocket(comment({id_segment: 100, message: '{@team@}'}))
      expect(mark('100').notes).toEqual(['Comment added'])
    })

    it('marks a thread resolved, by an anonymous user as another user', () => {
      handleCommentFromSocket(
        comment({message_type: 2, is_anonymous: 1, full_name: 'Translator'}),
      )

      expect(mark('101')).toEqual(
        expect.objectContaining({by: 'other', notes: ['Thread resolved']}),
      )
    })

    it('marks a comment the user added in another tab as theirs', () => {
      handleCommentFromSocket(comment({uid: 1, origin: 'another-tab-hash'}))

      expect(mark('101')).toEqual(
        expect.objectContaining({
          by: 'self',
          notes: ['Comment added: “Please check this”'],
        }),
      )
    })

    it('marks a thread the user resolved in another tab as theirs', () => {
      handleCommentFromSocket(
        comment({uid: 1, message_type: 2, origin: 'another-tab-hash'}),
      )

      expect(mark('101')).toEqual(
        expect.objectContaining({by: 'self', notes: ['Thread resolved']}),
      )
    })

    it('marks an anonymous comment from another tab as another user, with no uid to match', () => {
      setOwnUid(null)

      handleCommentFromSocket(
        comment({uid: null, is_anonymous: 1, origin: 'another-tab-hash'}),
      )

      expect(mark('101')).toEqual(expect.objectContaining({by: 'other'}))
    })

    it.each([
      ['written in this tab', {uid: 2, origin: 'OWN'}],
      ['by the user, from a server that sends no origin', {uid: 1}],
      ['deleted', {message_type: '2', uid: undefined}],
      ['of another type', {message_type: 3}],
      ['on a segment not loaded', {id_segment: 999}],
    ])('does not mark a comment %s', (_, overrides) => {
      handleCommentFromSocket(
        comment({
          ...overrides,
          ...(overrides.origin === 'OWN' && {origin: ownOrigin}),
        }),
      )

      expect(mark(String(overrides.id_segment ?? 101))).toBeUndefined()
    })

    it('does not mark an anonymous comment when the user has no uid either', () => {
      setOwnUid(null)

      handleCommentFromSocket(comment({uid: null}))

      expect(mark('101')).toBeUndefined()
    })
  })

  it('forgets every mark on reset', () => {
    handleSegmentsUpdated(event())

    resetSegmentSync()

    expect(mark('101')).toBeUndefined()
  })
})
