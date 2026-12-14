import PropTypes from 'prop-types'
import React from 'react'
import {Button, BUTTON_TYPE} from '../common/Button/Button'
import IconErrorOutline from '../../../img/icons/IconErrorOutline'

const allowHTML = (string) => {
  return {__html: string}
}

const AlertModal = ({
  text,
  successCallback,
  closeOnSuccess,
  onClose,
  buttonText,
}) => {
  const closeModal = () => {
    successCallback?.()
    if (closeOnSuccess) onClose()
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
            <Button type={BUTTON_TYPE.PRIMARY} onClick={() => closeModal()}>
              {buttonText ? buttonText : 'Got it'}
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
  buttonText: PropTypes.string,
}

// Shown by ModalContainer next to the title
AlertModal.headerIcon = (
  <span className="matecat-modal-icon matecat-modal-icon-critical">
    <IconErrorOutline size={24} />
  </span>
)

export default AlertModal
