import React, {useState} from 'react'
import ModalsActions from '../../actions/ModalsActions'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'
import {Checkbox, CHECKBOX_SIZE, CHECKBOX_STATE} from '../common/Checkbox'
import WarningModal from './WarningModal'

export const HIDE_UNMODIFIED_FUZZY_MATCH_MODAL_STORAGE =
  'unmodified-fuzzy-match-modal' + config.id_job + '-' + config.userMail

/**
 * Warns the translator when a fuzzy TM match is about to be confirmed without
 * any modification. A "don't show again" checkbox persists the choice for the
 * current job and user (same pattern used for the ICE unlock and copy-source
 * modals, scoped per user like JobMetadata's instructions popup).
 */
export const UnmodifiedFuzzyMatchModal = ({
  successCallback,
  cancelCallback,
}) => {
  const [dontShowAgain, setDontShowAgain] = useState(false)

  const persistDontShowAgain = () => {
    if (dontShowAgain) {
      localStorage.setItem(HIDE_UNMODIFIED_FUZZY_MATCH_MODAL_STORAGE, 1)
    }
  }

  const onConfirm = () => {
    persistDontShowAgain()
    ModalsActions.onCloseModal()
    successCallback?.()
  }

  const onCancel = () => {
    persistDontShowAgain()
    ModalsActions.onCloseModal()
    cancelCallback?.()
  }

  return (
    <div className="message-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              You are confirming a fuzzy match without making any changes. Fuzzy
              matches usually need editing because the source text is different.
              Are you sure you want to proceed?
            </p>
          </div>
          <div className="modal-grid__footer modal-grid__footer-split">
            <Checkbox
              id="checkbox_unmodified_fuzzy"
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
                onClick={onCancel}
              >
                Cancel
              </Button>
              <Button
                type={BUTTON_TYPE.PRIMARY}
                tabIndex={0}
                onClick={onConfirm}
              >
                Confirm anyway
              </Button>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}

// Shown by ModalContainer next to the title
UnmodifiedFuzzyMatchModal.headerIcon = WarningModal.headerIcon

export default UnmodifiedFuzzyMatchModal
