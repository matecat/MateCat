import {useEffect, useState} from 'react'
import SegmentStore from '../../../../stores/SegmentStore'
import SegmentConstants from '../../../../constants/SegmentConstants'

// Values of the type SegmentActions.showIssuesMessage is called with.
const MESSAGE_BY_TYPE = {
  0: null,
  1: 'mandatory',
  2: 'selection',
}

export const ISSUE_MESSAGE = {
  // The segment cannot be approved without an issue
  MANDATORY: 'mandatory',
  // Text is selected in the target: the next issue is filed on it
  SELECTION: 'selection',
}

/**
 * The message the panel of segment `sid` shows above the issue form, set
 * through SegmentActions.showIssuesMessage.
 *
 * @returns {[string|null, Function]} the message and a setter to clear it
 */
export const useIssueMessage = (sid) => {
  const [message, setMessage] = useState(null)

  useEffect(() => {
    const onMessage = (messageSid, type) => {
      if (String(messageSid) !== String(sid)) return
      setMessage(MESSAGE_BY_TYPE[type] ?? null)
    }
    SegmentStore.addListener(SegmentConstants.SHOW_ISSUE_MESSAGE, onMessage)
    return () =>
      SegmentStore.removeListener(
        SegmentConstants.SHOW_ISSUE_MESSAGE,
        onMessage,
      )
  }, [sid])

  return [message, setMessage]
}
