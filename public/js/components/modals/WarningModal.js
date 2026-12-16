import React from 'react'
import AlertModal from './AlertModal'
import AlertIcon from '../../../img/icons/AlertIcon'

// Same as AlertModal, with the warning icon next to the title
const WarningModal = (props) => <AlertModal {...props} />

WarningModal.propTypes = AlertModal.propTypes

// Shown by ModalContainer next to the title
WarningModal.headerIcon = (
  <span
    className="matecat-modal-icon matecat-modal-icon-warning"
    data-testid="modal-header-icon"
  >
    <AlertIcon size={24} />
  </span>
)

export default WarningModal
