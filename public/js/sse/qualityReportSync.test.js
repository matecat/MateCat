import React from 'react'
import {act, render, screen, waitFor} from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import {http, HttpResponse} from 'msw'
import {mswServer} from '../../mocks/mswServer'
import NotificationBox from '../components/notificationsComponent/NotificationBox'
import QualityReportActions from '../actions/QualityReportActions'
import QualityReportStore from '../stores/QualityReportStore'
import QualityReportConstants from '../constants/QualityReportConstants'
import {
  handleQualityReportEvent,
  REFRESH_DELAY_MS,
  reset,
} from './qualityReportSync'

const jobUrl = 'http://localhost/api/app/jobs/72/jobpwd'

const event = (overrides = {}) => ({
  id_job: 72,
  job_first_segment: 100,
  origin: 'someone-elses-hash',
  action: 'set_translation',
  segments: [],
  ...overrides,
})

describe('qualityReportSync', () => {
  let reportRequests
  let segmentRequests
  let renderedReports

  const onReport = (job) => renderedReports.push(job.get('id'))

  // Past the debounce, then past the moment the notice shows itself: it ignores a close before that
  const settle = async () => {
    await act(() => jest.advanceTimersByTimeAsync(REFRESH_DELAY_MS))
    await act(() => jest.advanceTimersByTimeAsync(100))
  }

  beforeEach(() => {
    // fetch reads its body through these: faking them never lets a response resolve
    jest.useFakeTimers({
      doNotFake: ['nextTick', 'setImmediate', 'queueMicrotask'],
    })
    global.config = {
      ...global.config,
      basepath: 'http://localhost/',
      enableMultiDomainApi: false,
      id_job: '72',
      password: 'jobpwd',
      first_job_segment: undefined,
    }
    reportRequests = 0
    segmentRequests = []
    renderedReports = []
    mswServer.use(
      http.get(jobUrl, () => {
        reportRequests++
        return HttpResponse.json({job: {chunks: [{id: 72}]}})
      }),
      http.get(`${jobUrl}/quality-report/segments`, ({request}) => {
        segmentRequests.push(new URL(request.url).searchParams)
        return HttpResponse.json({segments: [], _links: {}})
      }),
    )
    QualityReportStore.addListener(
      QualityReportConstants.RENDER_REPORT,
      onReport,
    )
    // Every test reads the notice the page shows
    // eslint-disable-next-line testing-library/no-render-in-lifecycle
    render(<NotificationBox />)
  })

  afterEach(() => {
    QualityReportStore.removeListener(
      QualityReportConstants.RENDER_REPORT,
      onReport,
    )
    reset()
    jest.useRealTimers()
  })

  test('a burst of changes reloads the summary once and leaves the segment list alone', async () => {
    handleQualityReportEvent(event())
    handleQualityReportEvent(event({action: 'issue_added'}))
    handleQualityReportEvent(event({action: 'bulk_status'}))

    await settle()

    expect(reportRequests).toBe(1)
    await waitFor(() => expect(renderedReports).toEqual([72]))
    expect(segmentRequests).toHaveLength(0)
    expect(screen.getAllByText('This report has changed')).toHaveLength(1)
  })

  test('waits for the burst to end before reloading', async () => {
    handleQualityReportEvent(event())
    await act(() => jest.advanceTimersByTimeAsync(REFRESH_DELAY_MS - 1))
    handleQualityReportEvent(event())
    await act(() => jest.advanceTimersByTimeAsync(REFRESH_DELAY_MS - 1))

    expect(reportRequests).toBe(0)

    await act(() => jest.advanceTimersByTimeAsync(1))

    expect(reportRequests).toBe(1)
  })

  test('a change to another job reloads nothing', async () => {
    handleQualityReportEvent(event({id_job: 73}))

    await settle()

    expect(reportRequests).toBe(0)
    expect(
      screen.queryByText('This report has changed'),
    ).not.toBeInTheDocument()
  })

  test('a change to another chunk of the job reloads nothing', async () => {
    config.first_job_segment = '100'

    handleQualityReportEvent(event({job_first_segment: 500}))
    await settle()

    expect(reportRequests).toBe(0)
  })

  test('a change to the chunk of this report reloads it', async () => {
    config.first_job_segment = '100'

    handleQualityReportEvent(event())
    await settle()

    expect(reportRequests).toBe(1)
  })

  test('a page config without the chunk keeps every change to the job', async () => {
    handleQualityReportEvent(event({job_first_segment: 500}))
    await settle()

    expect(reportRequests).toBe(1)
  })

  test('a second burst keeps a single notice on screen', async () => {
    handleQualityReportEvent(event())
    await settle()
    handleQualityReportEvent(event())
    await settle()

    expect(reportRequests).toBe(2)
    expect(screen.getAllByText('This report has changed')).toHaveLength(1)
  })

  test('the notice survives a failed summary reload', async () => {
    mswServer.use(http.get(jobUrl, () => HttpResponse.json({}, {status: 500})))
    handleQualityReportEvent(event())

    await settle()

    expect(renderedReports).toEqual([])
    expect(screen.getByText('This report has changed')).toBeInTheDocument()
  })

  test('Reload reloads the list with the current filter and dismisses the notice', async () => {
    const user = userEvent.setup({advanceTimers: jest.advanceTimersByTime})
    QualityReportActions.filterSegments({status: 'APPROVED'}, null)
    await act(() => jest.advanceTimersByTimeAsync(0))
    segmentRequests = []
    handleQualityReportEvent(event())
    await settle()

    await user.click(screen.getByRole('button', {name: 'Reload'}))
    await act(() => jest.advanceTimersByTimeAsync(1500))

    await waitFor(() => expect(segmentRequests).toHaveLength(1))
    expect(segmentRequests[0].get('filter[status]')).toBe('APPROVED')
    expect(segmentRequests[0].has('ref_segment')).toBe(false)
    expect(
      screen.queryByText('This report has changed'),
    ).not.toBeInTheDocument()
  })

  test('Reload without a filter reloads the list the page opened with', async () => {
    const user = userEvent.setup({advanceTimers: jest.advanceTimersByTime})
    QualityReportActions.loadInitialAjaxData({id_segment: null})
    await act(() => jest.advanceTimersByTimeAsync(0))
    segmentRequests = []
    handleQualityReportEvent(event())
    await settle()

    await user.click(screen.getByRole('button', {name: 'Reload'}))
    await act(() => jest.advanceTimersByTimeAsync(1500))

    await waitFor(() => expect(segmentRequests).toHaveLength(1))
    expect([...segmentRequests[0].keys()]).toEqual([])
  })
})
