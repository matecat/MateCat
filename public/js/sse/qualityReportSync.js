import React from 'react'
import QualityReportActions from '../actions/QualityReportActions'
import {isForOpenChunk} from './segmentSync'
import {
  addNotification,
  removeNotification,
} from '../actions/notificationActions'
import {
  Button,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../components/common/Button/Button'

/**
 * Keeps the quality report in step with the writes made to its job elsewhere, from the
 * segments_updated, segment_issues_updated and bulk_action_completed socket events. The summary
 * is reloaded on its own; the paged segment list is not, because reloading it would drop the
 * pages already scrolled in: a notice offers to reload it instead.
 */

export const REFRESH_DELAY_MS = 2000
export const REPORT_CHANGED_UID = 'quality-report-changed'

let refreshTimer = null

/**
 * Whether the event belongs to the chunk of this report: the socket room is shared by every chunk
 * of the job. A page config without the chunk's first segment keeps every event of the job.
 */
const isForThisReport = (event) =>
  config.first_job_segment == null
    ? Number(event?.id_job) === Number(config.id_job)
    : isForOpenChunk(event)

const reloadSegments = () => {
  removeNotification({uid: REPORT_CHANGED_UID})
  QualityReportActions.reloadSegments()
}

const notifyReportChanged = () => {
  addNotification({
    uid: REPORT_CHANGED_UID,
    title: 'This report has changed',
    // Inline content only: the notification renders the text inside a <p>
    text: (
      <>
        Segments or issues were changed in this job. Reload the list to see the
        latest version.
        <span className="notification-item-actions">
          <Button
            type={BUTTON_TYPE.PRIMARY}
            size={BUTTON_SIZE.SMALL}
            // The shared button leaves the tab order by default
            tabIndex="0"
            onClick={reloadSegments}
          >
            Reload
          </Button>
        </span>
      </>
    ),
    type: 'info',
    autoDismiss: false,
  })
}

/** One summary reload and one notice for a burst of events. */
export const scheduleRefresh = () => {
  clearTimeout(refreshTimer)
  refreshTimer = setTimeout(() => {
    refreshTimer = null
    QualityReportActions.refreshReport()
    notifyReportChanged()
  }, REFRESH_DELAY_MS)
}

export const handleQualityReportEvent = (event) => {
  if (!isForThisReport(event)) return
  scheduleRefresh()
}

/** For tests: drops a pending refresh. */
export const reset = () => {
  clearTimeout(refreshTimer)
  refreshTimer = null
}
