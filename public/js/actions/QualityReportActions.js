import AppDispatcher from '../stores/AppDispatcher'
import QRConstants from '../constants/QualityReportConstants'
import {getQualityReportSegmentsFiles} from '../api/getQualityReportSegmentsFiles'
import {getQualityReportInfo} from '../api/getQualityReportInfo'

// The filter the segment list was last loaded with, so that a reload keeps it
let currentFilter = null

let QualityReportActions = {
  loadInitialAjaxData(data) {
    currentFilter = data
    getQualityReportSegmentsFiles(data).then((response) => {
      if (response.segments) {
        AppDispatcher.dispatch({
          actionType: QRConstants.RENDER_SEGMENTS_QR,
          files: response,
        })
      }
    })
    getQualityReportInfo().then((response) => {
      if (response.job) {
        AppDispatcher.dispatch({
          actionType: QRConstants.RENDER_REPORT,
          job: response.job.chunks[0],
        })
      }
    })
  },

  getMoreQRSegments(filter, segmentId) {
    AppDispatcher.dispatch({
      actionType: QRConstants.LOADING_MORE_SEGMENTS,
    })
    getQualityReportSegmentsFiles(filter, segmentId).then((response) => {
      if (response.segments && response.segments.length > 0) {
        AppDispatcher.dispatch({
          actionType: QRConstants.ADD_SEGMENTS_QR,
          files: response,
        })
      } else {
        AppDispatcher.dispatch({
          actionType: QRConstants.NO_MORE_SEGMENTS,
        })
      }
    })
  },

  /** Reloads the summary alone: the segment list keeps the pages already loaded. */
  refreshReport() {
    getQualityReportInfo()
      .then((response) => {
        if (response.job) {
          AppDispatcher.dispatch({
            actionType: QRConstants.RENDER_REPORT,
            job: response.job.chunks[0],
          })
        }
      })
      // A failed background refresh keeps the summary on screen; the next change retries it
      .catch(() => {})
  },

  /** Reloads the segment list from the start, with the filter it was last loaded with. */
  reloadSegments() {
    QualityReportActions.filterSegments(currentFilter, null)
  },

  filterSegments(filter, segmentId) {
    currentFilter = filter
    getQualityReportSegmentsFiles(filter, segmentId).then((response) => {
      if (response.segments) {
        AppDispatcher.dispatch({
          actionType: QRConstants.RENDER_SEGMENTS_QR,
          files: response,
        })
      }
    })
  },
}

export default QualityReportActions
