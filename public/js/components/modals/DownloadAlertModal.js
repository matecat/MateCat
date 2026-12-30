import React from 'react'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'
import ModalsActions from '../../actions/ModalsActions'
import WarningModal from './WarningModal'

export const DownloadAlertModal = ({
  successCallback,
  successCallbackWithoutErrors,
  cancelCallback,
}) => {
  return (
    <div className="message-modal download-alert-modal">
      <div className="matecat-modal-middle">
        <div className={'modal-grid'}>
          <div className="modal-grid__body">
            The translation has issues (e.g. missing tags or over‑length text)
            that may cause failed downloads, missing placeholders, or lost
            formatting.
            <br />
            <br />
            You can:
            <ul
              style={{
                'list-style': 'disc',
                'margin-left': '40px',
              }}
            >
              <li>
                <b>Review issues and fix them</b> before download
              </li>
              {config.ownerIsMe && (
                <li>
                  <b>Download the target file as it is</b>
                </li>
              )}
              <li>
                <b>Download the target file with error markers</b> (in this
                version, segments with issues will have the source text instead
                of the translation, wrapped in <b>UNTRANSLATED_CONTENT</b>)
              </li>
            </ul>
            <br />
          </div>
          <div className="modal-buttons">
            <Button
              type={BUTTON_TYPE.DEFAULT}
              mode={BUTTON_MODE.OUTLINE}
              onClick={() => {
                ModalsActions.onCloseModal()
                cancelCallback()
              }}
            >
              Fix issues
            </Button>
            <div>
              {config.ownerIsMe && (
                <Button
                  type={BUTTON_TYPE.PRIMARY}
                  onClick={() => {
                    ModalsActions.onCloseModal()
                    successCallbackWithoutErrors()
                  }}
                >
                  Download
                </Button>
              )}

              <Button
                type={BUTTON_TYPE.PRIMARY}
                onClick={() => {
                  ModalsActions.onCloseModal()
                  successCallback()
                }}
              >
                Download with markers
              </Button>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}

// Shown by ModalContainer next to the title: the same warning icon as WarningModal
DownloadAlertModal.headerIcon = WarningModal.headerIcon
