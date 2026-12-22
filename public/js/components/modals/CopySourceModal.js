import React, {useState} from 'react'
import Cookies from 'js-cookie'
import ModalsActions from '../../actions/ModalsActions'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'
import {COPY_SOURCE_COOKIE} from '../../constants/ModalKeys'
import {Checkbox, CHECKBOX_SIZE, CHECKBOX_STATE} from '../common/Checkbox'

const CopySourceModal = ({confirmCopyAllSources, abortCopyAllSources}) => {
  const [dontShowAgain, setDontShowAgain] = useState(false)

  const checkCheckbox = () => {
    if (dontShowAgain) {
      sessionStorage.setItem(COPY_SOURCE_COOKIE, 0)
      Cookies.set(
        COPY_SOURCE_COOKIE,
        '0',
        //expiration: 1 day
        {expires: 1, secure: true},
      )
    } else {
      sessionStorage.removeItem(COPY_SOURCE_COOKIE)
    }
  }

  const copyAllSources = () => {
    confirmCopyAllSources()
    checkCheckbox()
    ModalsActions.onCloseModal()
  }

  const copySegmentOnly = () => {
    abortCopyAllSources()
    checkCheckbox()
    ModalsActions.onCloseModal()
  }

  return (
    <div className="message-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              You can copy the source text to the target of this segment only,
              or of all new segments in the job. This action can&apos;t be
              undone.
            </p>
          </div>
          <div className="modal-grid__footer modal-grid__footer-split">
            <Checkbox
              id="copy_s2t_dont_show"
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
                onClick={copyAllSources}
              >
                All new segments
              </Button>
              <Button type={BUTTON_TYPE.PRIMARY} onClick={copySegmentOnly}>
                This segment only
              </Button>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}

export default CopySourceModal
