import React, {useState} from 'react'

import CatToolActions from '../../actions/CatToolActions'
import ModalsActions from '../../actions/ModalsActions'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'

const RevisionFeedbackModal = (props) => {
  const [sending, setSending] = useState(false)
  const [feedback, setFeedback] = useState(props.feedback)
  const [buttonEnabled, setButtonEnabled] = useState(false)

  const sendFeedback = () => {
    setSending(true)
    CatToolActions.sendRevisionFeedback(feedback)
      .then(() => {
        setTimeout(() => CatToolActions.reloadQualityReport())
        ModalsActions.onCloseModal()
        var notification = {
          title: 'Feedback submitted',
          text: 'Feedback has been submitted correctly',
          type: 'success',
        }
        CatToolActions.addNotification(notification)
      })
      .catch(() => {
        // Let the reviewer try again
        setSending(false)
        var notification = {
          title: 'Feedback not sent',
          text: 'An error occurred while sending feedback please try again or contact support.',
          type: 'error',
        }
        CatToolActions.addNotification(notification)
      })
  }

  const onChange = (e) => {
    let value = e.target.value
    if (value !== '') {
      setFeedback(value)
      setButtonEnabled(true)
    } else {
      setFeedback(value)
      setButtonEnabled(false)
    }
  }

  const sendLabel = props.feedback ? 'Modify' : 'Submit'
  return (
    <div className="message-modal feedback-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              Please leave some feedback for the{' '}
              {props.revisionNumber === 1 ? 'translator' : 'reviser'} on the job
              quality.
            </p>
            <textarea
              className="feedback-modal-textarea"
              value={feedback}
              placeholder="Leave your feedback here"
              onChange={onChange}
            />
          </div>
          <div className="modal-grid__footer">
            <Button
              type={BUTTON_TYPE.DEFAULT}
              mode={BUTTON_MODE.GHOST}
              onClick={() => ModalsActions.onCloseModal()}
            >
              {props.feedback ? 'Close' : "I'll do it later"}
            </Button>
            <Button
              type={BUTTON_TYPE.PRIMARY}
              disabled={sending || !buttonEnabled}
              onClick={() => sendFeedback()}
            >
              {sendLabel}
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}

export default RevisionFeedbackModal
