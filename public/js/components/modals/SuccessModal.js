import PropTypes from 'prop-types'
import React from 'react'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../common/Button/Button'
import IconClose from '../../../img/icons/IconClose'
import CircleCheckmark from '../../../img/icons/CircleCheckmark'
import ModalsActions from '../../actions/ModalsActions'

const SuccessModal = ({title, text, confirmText, onConfirm}) => {
  const closeModal = () => ModalsActions.onCloseModal()

  const handleConfirm = () => {
    if (onConfirm) onConfirm()
    closeModal()
  }

  return (
    <div className="success-modal">
      <div className="matecat-modal-header">
        <div className="success-modal-title">
          <span className="success-modal-icon">
            <CircleCheckmark size={24} />
          </span>
          {title && <h2>{title}</h2>}
        </div>
        {text && <p className="matecat-modal-supporting">{text}</p>}
        <Button
          type={BUTTON_TYPE.ICON}
          size={BUTTON_SIZE.ICON_STANDARD}
          mode={BUTTON_MODE.GHOST}
          onClick={closeModal}
          className="matecat-modal-close"
          testId="success-modal-close"
          tabIndex={0}
        >
          <IconClose size={24} />
          <span className="visually-hidden">Close</span>
        </Button>
      </div>
      {confirmText && (
        <div className="success-modal-footer">
          <Button
            type={BUTTON_TYPE.PRIMARY}
            tabIndex={0}
            onClick={handleConfirm}
          >
            {confirmText}
          </Button>
        </div>
      )}
    </div>
  )
}

SuccessModal.propTypes = {
  title: PropTypes.string,
  text: PropTypes.string,
  confirmText: PropTypes.string,
  onConfirm: PropTypes.func,
}

export default SuccessModal
