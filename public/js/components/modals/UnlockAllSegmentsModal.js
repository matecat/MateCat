import React, {useState} from 'react'
import SegmentStore from '../../stores/SegmentStore'
import {getFilteredSegments} from '../../api/getFilteredSegments'
import SegmentActions from '../../actions/SegmentActions'
import ModalsActions from '../../actions/ModalsActions'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'
import {Checkbox, CHECKBOX_SIZE, CHECKBOX_STATE} from '../common/Checkbox'

export const HIDE_UNLOCK_ALL_SEGMENTS_MODAL_STORAGE =
  'unlock-segments-modal' + config.id_job
export const UnlockAllSegmentsModal = () => {
  const [dontShowAgain, setDontShowAgain] = useState(false)
  const successCallback = () => {
    // currentPassword, not password: in a revision the job password names the translate phase, and
    // the server reads the phase off the credential it is given, so asking with it returns the locked
    // segments of a phase this editor is not on.
    getFilteredSegments(config.id_job, config.currentPassword, {
      sample: {type: 'locked'},
    }).then((data) => {
      SegmentActions.unlockSegments(data.segment_ids)
      SegmentStore.consecutiveUnlockSegments = []
    })
    checkboxCheck()
    ModalsActions.onCloseModal()
  }

  const checkboxCheck = () => {
    if (dontShowAgain) {
      localStorage.setItem(HIDE_UNLOCK_ALL_SEGMENTS_MODAL_STORAGE, 1)
    }
  }

  const cancel = () => {
    SegmentStore.consecutiveUnlockSegments = []
    checkboxCheck()
    ModalsActions.onCloseModal()
  }

  return (
    <div className="message-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              You&apos;ve unlocked several segments in a row. Do you want to
              unlock all locked segments in this job?
            </p>
          </div>
          <div className="modal-grid__footer modal-grid__footer-split">
            <Checkbox
              id="checkbox_unlock"
              className="modal-grid__footer-checkbox"
              label="Don't show again for this job"
              size={CHECKBOX_SIZE.SMALL}
              value={
                dontShowAgain
                  ? CHECKBOX_STATE.CHECKED
                  : CHECKBOX_STATE.UNCHECKED
              }
              onChange={(isChecked) => setDontShowAgain(isChecked)}
            />
            <div className="modal-grid__footer-actions">
              <Button
                type={BUTTON_TYPE.DEFAULT}
                mode={BUTTON_MODE.GHOST}
                tabIndex={0}
                onClick={cancel}
              >
                Cancel
              </Button>
              <Button
                type={BUTTON_TYPE.PRIMARY}
                tabIndex={0}
                onClick={successCallback}
              >
                Unlock all
              </Button>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
