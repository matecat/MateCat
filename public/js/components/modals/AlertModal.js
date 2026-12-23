import PropTypes from 'prop-types'
import React from 'react'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'
import IconErrorOutline from '../../../img/icons/IconErrorOutline'

const allowHTML = (string) => {
  return {__html: string}
}

const AlertModal = ({
  text,
  successCallback,
  closeOnSuccess,
  onClose,
  successText,
  cancelText,
  cancelCallback,
  successType = BUTTON_TYPE.PRIMARY,
}) => {
  const closeModal = () => {
    successCallback?.()
    if (closeOnSuccess) onClose()
  }

  const cancel = () => {
    cancelCallback?.()
    onClose?.()
  }

  return (
    <div className="message-modal">
      <div className="matecat-modal-middle">
        <div className={'modal-grid alert_modal'}>
          <div className="matecat-modal-body">
            {typeof text === 'string' ? (
              <p dangerouslySetInnerHTML={allowHTML(text)} />
            ) : (
              text
            )}
          </div>
          <div className="modal-grid__footer">
            {(cancelText || cancelCallback) && (
              <Button
                type={BUTTON_TYPE.DEFAULT}
                mode={BUTTON_MODE.GHOST}
                onClick={cancel}
              >
                {cancelText ? cancelText : 'Cancel'}
              </Button>
            )}
            <Button type={successType} onClick={() => closeModal()}>
              {successText ? successText : 'Got it'}
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}

AlertModal.propTypes = {
  text: PropTypes.node,
  successCallback: PropTypes.func,
  closeOnSuccess: PropTypes.bool,
  onClose: PropTypes.func,
  successText: PropTypes.string,
  // A Cancel button is shown when either is passed; it always closes the modal
  cancelText: PropTypes.string,
  cancelCallback: PropTypes.func,
  // Button type of the main action, e.g. BUTTON_TYPE.CRITICAL to delete
  successType: PropTypes.oneOf(Object.values(BUTTON_TYPE)),
}

// Shown by ModalContainer next to the title
AlertModal.headerIcon = (
  <span
    className="matecat-modal-icon matecat-modal-icon-critical"
    data-testid="modal-header-icon"
  >
    <IconErrorOutline size={24} />
  </span>
)

export default AlertModal
